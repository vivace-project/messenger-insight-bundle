<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Backend\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Vivace\MessengerInsightBundle\Action\ActionResult;
use Vivace\MessengerInsightBundle\Action\ActionStatus;
use Vivace\MessengerInsightBundle\Action\MessageActions;
use Vivace\MessengerInsightBundle\Audit\ActionContext;
use Vivace\MessengerInsightBundle\Backend\Security\InsightRoles;
use Vivace\MessengerInsightBundle\Backend\Security\Permissions;
use Vivace\MessengerInsightBundle\Backend\View\ResultView;
use Vivace\MessengerInsightBundle\Scheduling\PauseManager;
use Vivace\MessengerInsightBundle\Scheduling\ScheduleInspector;
use Vivace\MessengerInsightBundle\Scheduling\TaskTrigger;
use Vivace\MessengerInsightBundle\Transport\QueueInspector;

/**
 * Changing backend actions on transport messages and schedules: POST only, CSRF token, an explicit confirmation step
 * (the first POST changes nothing), the role and the capability on the server, the actor from the authenticated user.
 * The result goes as plain data into a flash and is shown on the page of the action (POST, redirect, GET).
 *
 * @internal
 */
final class ActionController extends AbstractController
{
    public const string MESSAGE_TOKEN = 'vivace_messenger_insight_message_action';
    public const string SCHEDULE_TOKEN = 'vivace_messenger_insight_schedule_action';
    public const int MAX_IDS = 500;
    private const int MAX_ID_LENGTH = 255;

    public function __construct(
        private readonly Permissions $permissions,
        private readonly ?QueueInspector $queues,
        private readonly ?MessageActions $messages,
        private readonly ?PauseManager $pauses,
        private readonly ?TaskTrigger $trigger,
        private readonly ?ScheduleInspector $schedules,
        private readonly string $timezone,
    ) {
    }

    public function message(Request $request, string $name): Response
    {
        $operation = $request->request->getString('operation');
        if (!\in_array($operation, ['retry', 'remove'], true)) {
            throw $this->createNotFoundException();
        }
        $this->permissions->require(InsightRoles::VIEW, 'retry' === $operation ? InsightRoles::RETRY : InsightRoles::REMOVE);
        if (null === $this->messages || null === $this->queues?->transport($name)) {
            throw $this->createNotFoundException();
        }
        $this->requireToken($request, self::MESSAGE_TOKEN);
        $ids = $this->ids($request);
        if ([] === $ids) {
            return $this->finish($request, ResultView::action($operation, $name, new ActionResult(ActionStatus::NotProcessed, 'no_selection')), 'transport', ['name' => $name]);
        }
        if (!$request->request->getBoolean('confirmed')) {
            return $this->render('@VivaceMessengerInsight/pages/confirm.html.twig', [
                'kind' => 'message',
                'operation' => $operation,
                'target' => $name,
                'ids' => $ids,
                'action' => $this->generateUrl('vivace_messenger_insight_message_action', ['name' => $name]),
                'fields' => ['operation' => $operation],
                'token' => self::MESSAGE_TOKEN,
                'back' => $this->generateUrl('vivace_messenger_insight_transport', ['name' => $name]),
            ]);
        }
        $context = $this->permissions->actionContext();
        $result = 1 === \count($ids)
            ? ResultView::action($operation, $name, 'retry' === $operation ? $this->messages->retry($name, $ids[0], $context) : $this->messages->remove($name, $ids[0], $context))
            : ResultView::batch($operation, $name, 'retry' === $operation ? $this->messages->retryBatch($name, $ids, $context) : $this->messages->removeBatch($name, $ids, $context));

        return $this->finish($request, $result, 'transport', ['name' => $name]);
    }

    public function schedule(Request $request): Response
    {
        $operation = $request->request->getString('operation');
        if (!\in_array($operation, ['pause', 'resume', 'trigger'], true)) {
            throw $this->createNotFoundException();
        }
        $this->permissions->require(InsightRoles::VIEW, 'trigger' === $operation ? InsightRoles::TRIGGER : InsightRoles::PAUSE);
        if (('trigger' === $operation && null === $this->trigger) || ('trigger' !== $operation && null === $this->pauses)) {
            throw $this->createNotFoundException();
        }
        $this->requireToken($request, self::SCHEDULE_TOKEN);
        $schedule = $request->request->getString('schedule');
        $task = '' === $request->request->getString('task') ? null : $request->request->getString('task');
        $reason = trim($request->request->getString('reason'));
        $resumeAt = $request->request->getString('resume_at');
        $target = $schedule.(null === $task ? '' : ' / '.$task);
        if ('' === $schedule || \strlen($schedule) > self::MAX_ID_LENGTH || (null !== $task && \strlen($task) > self::MAX_ID_LENGTH) || ('trigger' === $operation && null === $task)) {
            return $this->finish($request, ResultView::action($operation, $target, new ActionResult(ActionStatus::Failed, 'invalid_scope')), 'schedules');
        }
        $resume = null;
        if ('pause' === $operation && '' !== $resumeAt) {
            $resume = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $resumeAt, new \DateTimeZone($this->timezone));
            if (false === $resume) {
                return $this->finish($request, ResultView::action($operation, $target, new ActionResult(ActionStatus::Failed, 'invalid_resume_at')), 'schedules');
            }
        }
        if (mb_strlen($reason) > ActionContext::MAX_LENGTH || !mb_check_encoding($reason, 'UTF-8')) {
            return $this->finish($request, ResultView::action($operation, $target, new ActionResult(ActionStatus::Failed, 'invalid_reason')), 'schedules');
        }
        if (!$request->request->getBoolean('confirmed')) {
            return $this->render('@VivaceMessengerInsight/pages/confirm.html.twig', [
                'kind' => 'schedule',
                'operation' => $operation,
                'target' => $target,
                'ids' => [],
                'action' => $this->generateUrl('vivace_messenger_insight_schedule_action'),
                'fields' => ['operation' => $operation, 'schedule' => $schedule, 'task' => $task ?? ''],
                'resume_at' => $resume,
                'reason' => $reason,
                'paused' => 'trigger' === $operation && $this->paused($schedule, $task),
                'token' => self::SCHEDULE_TOKEN,
                'back' => $this->generateUrl('vivace_messenger_insight_schedules'),
            ]);
        }
        $context = $this->permissions->actionContext('' === $reason ? null : $reason);
        $result = match ($operation) {
            'pause' => $this->pauses?->pause($schedule, $task, $context, $resume),
            'resume' => $this->pauses?->resume($schedule, $task, $context),
            'trigger' => null === $task ? null : $this->trigger?->trigger($schedule, $task, $context),
        };
        \assert($result instanceof ActionResult);

        return $this->finish($request, ResultView::action($operation, $target, $result), 'schedules');
    }

    /**
     * Whether the schedule or the task is paused (a hint on the trigger confirmation; the trigger itself decides).
     */
    private function paused(string $schedule, ?string $task): bool
    {
        try {
            $view = $this->schedules?->schedule($schedule);
        } catch (\Throwable) {
            return false;
        }

        return null !== $view && array_any($view->pauses, static fn (\Vivace\MessengerInsightBundle\Scheduling\PauseRow $p): bool => null === $p->taskId || $p->taskId === $task);
    }

    /**
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException
     */
    private function requireToken(Request $request, string $id): void
    {
        if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
    }

    /**
     * Explicitly selected ids: a bounded list of non-empty strings without control characters, duplicates removed by
     * the action service (and reported there).
     *
     * @return list<string>
     */
    private function ids(Request $request): array
    {
        $raw = $request->request->all()['ids'] ?? [];
        if (\is_string($raw)) {
            $raw = [$raw];
        }
        if (!\is_array($raw) || \count($raw) > self::MAX_IDS) {
            throw $this->createAccessDeniedException('Invalid selection.');
        }
        $ids = [];
        foreach ($raw as $id) {
            if (!\is_string($id) || '' === $id || \strlen($id) > self::MAX_ID_LENGTH || 1 === preg_match('/[\x00-\x1F\x7F]/', $id)) {
                throw $this->createAccessDeniedException('Invalid selection.');
            }
            $ids[] = $id;
        }

        return $ids;
    }

    /**
     * @param array<string, mixed>  $result
     * @param array<string, string> $parameters
     */
    private function finish(Request $request, array $result, string $page, array $parameters = []): Response
    {
        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add(ResultView::FLASH, $result);
        }

        return $this->redirectToRoute('vivace_messenger_insight_'.$page, $parameters, Response::HTTP_SEE_OTHER);
    }
}
