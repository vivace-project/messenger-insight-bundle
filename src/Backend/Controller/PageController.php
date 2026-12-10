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
use Symfony\Component\HttpFoundation\StreamedResponse;
use Vivace\MessengerInsightBundle\Action\MessageActions;
use Vivace\MessengerInsightBundle\Backend\Security\InsightRoles;
use Vivace\MessengerInsightBundle\Backend\Security\Permissions;
use Vivace\MessengerInsightBundle\Export\ExportFormat;
use Vivace\MessengerInsightBundle\Export\StatisticsExport;
use Vivace\MessengerInsightBundle\Read\ExecutionFilter;
use Vivace\MessengerInsightBundle\Read\FilterOptions;
use Vivace\MessengerInsightBundle\Read\InvalidFilter;
use Vivace\MessengerInsightBundle\Read\LiveData;
use Vivace\MessengerInsightBundle\Scheduling\PauseManager;
use Vivace\MessengerInsightBundle\Scheduling\ScheduleHistoryProvider;
use Vivace\MessengerInsightBundle\Scheduling\ScheduleInspector;
use Vivace\MessengerInsightBundle\Scheduling\TaskTrigger;
use Vivace\MessengerInsightBundle\Statistics\GroupTable;
use Vivace\MessengerInsightBundle\Statistics\Snapshot;
use Vivace\MessengerInsightBundle\Statistics\StatisticsProvider;
use Vivace\MessengerInsightBundle\Statistics\StatisticsSnapshots;
use Vivace\MessengerInsightBundle\Transport\QueueInspector;

/**
 * The five controller pages in the layout of the admin (dashboard, transports, workers, schedules, statistics) and the
 * live fragments. Every page and every fragment checks its role on the server; a fragment answers with no-store.
 * Pages of a disabled integration do not exist (404).
 *
 * @internal
 */
final class PageController extends AbstractController
{
    public const array SECTIONS = ['kpis', 'throughput', 'workers', 'transports', 'failures', 'latest', 'schedules'];
    public const int RUN_HISTORY_LIMIT = 10;

    public function __construct(
        private readonly Permissions $permissions,
        private readonly FilterOptions $options,
        private readonly LiveData $live,
        private readonly StatisticsSnapshots $statistics,
        private readonly ?QueueInspector $queues,
        private readonly ?MessageActions $messages,
        private readonly ?ScheduleInspector $schedules,
        private readonly ?ScheduleHistoryProvider $history,
        private readonly ?PauseManager $pauses,
        private readonly ?TaskTrigger $trigger,
        private readonly StatisticsExport $statisticsCsv,
    ) {
    }

    public function dashboard(): Response
    {
        $this->permissions->require(InsightRoles::VIEW);

        return $this->render('@VivaceMessengerInsight/pages/dashboard.html.twig', $this->sectionData(self::SECTIONS) + ['refresh' => true]);
    }

    public function fragment(Request $request, string $section): Response
    {
        $this->permissions->require(InsightRoles::VIEW);
        // the fragment of a missing optional integration does not exist, like its page
        $missing = match ($section) {
            'schedules' => null === $this->schedules,
            'workers' => !$this->live->hasWorkers(),
            'transports' => !$this->live->hasTransports(),
            default => false,
        };
        if (!\in_array($section, self::SECTIONS, true) || $missing) {
            throw $this->createNotFoundException();
        }
        $response = $this->render('@VivaceMessengerInsight/fragment/'.$section.'.html.twig', $this->sectionData([$section]) + ['full' => 'full' === $request->query->get('view')]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    public function transports(): Response
    {
        $this->permissions->require(InsightRoles::VIEW);
        if (null === $this->queues) {
            throw $this->createNotFoundException();
        }

        return $this->render('@VivaceMessengerInsight/pages/transports.html.twig', $this->sectionData(['transports']) + ['refresh' => true]);
    }

    public function transport(string $name): Response
    {
        $this->permissions->require(InsightRoles::VIEW);
        $info = $this->queues?->transport($name);
        if (null === $this->queues || null === $info) {
            throw $this->createNotFoundException();
        }
        $listing = $info->list->isSupported() ? $this->queues->list($name) : null;
        $consumers = null;
        try {
            $workers = $this->live->workers();
            if (null !== $workers && 'unavailable' !== $workers->state->value) {
                $consumers = array_values(array_map(static fn (\Vivace\MessengerInsightBundle\Worker\WorkerView $w): string => $w->label(), array_filter($workers->workers, static fn (\Vivace\MessengerInsightBundle\Worker\WorkerView $w): bool => \in_array($name, $w->transports, true))));
            }
        } catch (\Throwable) {
            $consumers = null; // unknown, never "no consumer"
        }

        return $this->render('@VivaceMessengerInsight/pages/transport.html.twig', [
            'info' => $info,
            'count' => $this->queues->count($name),
            'consumers' => $consumers,
            'listing' => $listing,
            'retry' => $this->operation('retry', $name, InsightRoles::RETRY),
            'remove' => $this->operation('remove', $name, InsightRoles::REMOVE),
        ]);
    }

    public function message(string $name, string $id): Response
    {
        $this->permissions->require(InsightRoles::VIEW);
        $info = $this->queues?->transport($name);
        if (null === $this->queues || null === $info || !$info->find->isSupported()) {
            throw $this->createNotFoundException();
        }
        try {
            $message = $this->queues->find($name, $id);
        } catch (\InvalidArgumentException) {
            throw $this->createNotFoundException(); // not a valid id of this transport
        } catch (\Throwable) {
            throw new \Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException(null, 'The transport cannot be read.');
        }
        if (null === $message) {
            throw $this->createNotFoundException();
        }
        // the live payload needs the payload right, the global switch and the capability of the transport
        $payloadAllowed = $this->permissions->livePayload() && $info->payload->isSupported();

        return $this->render('@VivaceMessengerInsight/pages/message.html.twig', [
            'info' => $info,
            'message' => $message,
            'payload' => $payloadAllowed ? $this->queues->payload($name, $id) : null,
            'payload_allowed' => $payloadAllowed,
            'can_list' => $this->permissions->granted(InsightRoles::EXECUTION_LIST),
            'retry' => $this->operation('retry', $name, InsightRoles::RETRY),
            'remove' => $this->operation('remove', $name, InsightRoles::REMOVE),
        ]);
    }

    public function workers(): Response
    {
        $this->permissions->require(InsightRoles::VIEW);
        if (!$this->live->hasWorkers()) {
            throw $this->createNotFoundException();
        }

        return $this->render('@VivaceMessengerInsight/pages/workers.html.twig', $this->sectionData(['workers']) + ['refresh' => true]);
    }

    public function schedules(): Response
    {
        $this->permissions->require(InsightRoles::VIEW);
        if (null === $this->schedules) {
            throw $this->createNotFoundException();
        }

        return $this->render('@VivaceMessengerInsight/pages/schedules.html.twig', $this->sectionData(['schedules']) + ['refresh' => true]);
    }

    public function statistics(Request $request): Response
    {
        $this->permissions->require(InsightRoles::VIEW);
        $query = $request->query->all();
        $dimension = \is_string($query['group'] ?? null) && \in_array($query['group'], GroupTable::DIMENSIONS, true) ? $query['group'] : GroupTable::CLASS_;
        $unit = \is_string($query['unit'] ?? null) && \in_array($query['unit'], ['5min', 'hour', 'day', 'week'], true) ? $query['unit'] : null;
        $sort = \is_string($query['sort'] ?? null) && \in_array($query['sort'], GroupTable::SORTS, true) ? $query['sort'] : 'attempts';
        $invalid = match (true) {
            isset($query['group']) && $query['group'] !== $dimension => 'group',
            isset($query['unit']) && '' !== $query['unit'] && $query['unit'] !== $unit => 'unit',
            isset($query['sort']) && $query['sort'] !== $sort => 'sort',
            default => null,
        };
        unset($query['group'], $query['unit'], $query['sort']);
        $error = null;
        try {
            if (null !== $invalid) {
                throw new InvalidFilter($invalid, 'invalid_value'); // refused visibly, no silent fallback
            }
            $filter = ExecutionFilter::fromQuery($query, new \DateTimeImmutable(), $this->live->zone(), '24h');
        } catch (InvalidFilter $e) {
            $error = ['field' => $e->field, 'reason' => $e->reason];
            $filter = ExecutionFilter::fromQuery([], new \DateTimeImmutable(), $this->live->zone(), '24h');
        }

        // root-tag groups only for windows of at most 24 hours: refused visibly, the key figures and the series stay
        $refused = null === $error && GroupTable::ROOT_TAG === $dimension && !StatisticsProvider::rootTagWindowAllowed($filter) ? 'root_tag_window' : null;
        $groups = null === $error && null === $refused ? $this->statistics->groups($filter, $dimension, StatisticsProvider::DEFAULT_GROUP_LIMIT) : null;
        // the key figures of the page are the totals of the group table (computed separately from the groups over the
        // same filter): one query instead of two; without groups (refused or unavailable) they are computed on their own
        $kpis = null;
        if (null === $error) {
            $kpis = $groups?->value instanceof GroupTable
                ? new Snapshot($groups->state, $groups->value->totals, $groups->computedAt, $groups->computedNow, $groups->reason)
                : $this->statistics->kpis($filter, StatisticsSnapshots::STATISTICS_TTL);
        }

        return $this->render('@VivaceMessengerInsight/pages/statistics.html.twig', [
            'filter' => $filter,
            'error' => $error,
            'dimension' => $dimension,
            'unit' => $unit,
            'kpis' => $kpis,
            'series' => null === $error ? $this->statistics->series($filter, $this->live->zone(), $unit, StatisticsSnapshots::STATISTICS_TTL) : null,
            'groups' => $groups,
            'refused' => $refused,
            'group_rows' => $groups?->value instanceof GroupTable ? $groups->value->sortedBy($sort) : [],
            'sort' => $sort,
            'sorts' => GroupTable::SORTS,
            'dimensions' => GroupTable::DIMENSIONS,
            'can_list' => $this->permissions->granted(InsightRoles::EXECUTION_LIST),
            'options' => $this->safely(fn (): array => $this->options->all())['value'] ?? [],
        ]);
    }

    /**
     * CSV of the group table of the statistics page with the same filter, dimension, sort, limits and snapshot
     * (aggregates only, no audit entry). A refused root-tag window or an invalid filter returns to the page, which
     * shows the refusal; an unavailable snapshot is no empty file.
     */
    public function statisticsExport(Request $request): Response
    {
        $this->permissions->require(InsightRoles::VIEW);
        $query = $request->query->all();
        $dimension = \is_string($query['group'] ?? null) && \in_array($query['group'], GroupTable::DIMENSIONS, true) ? $query['group'] : GroupTable::CLASS_;
        $sort = \is_string($query['sort'] ?? null) && \in_array($query['sort'], GroupTable::SORTS, true) ? $query['sort'] : 'attempts';
        $back = $this->redirectToRoute('vivace_messenger_insight_statistics', $query, Response::HTTP_SEE_OTHER);
        if ((isset($query['group']) && $query['group'] !== $dimension) || (isset($query['sort']) && $query['sort'] !== $sort)) {
            return $back;
        }
        unset($query['group'], $query['unit'], $query['sort']);
        try {
            $filter = ExecutionFilter::fromQuery($query, new \DateTimeImmutable(), $this->live->zone(), '24h');
        } catch (InvalidFilter) {
            return $back;
        }
        if (GroupTable::ROOT_TAG === $dimension && !StatisticsProvider::rootTagWindowAllowed($filter)) {
            return $back; // the same 24-hour rule as the page and the public service
        }
        $groups = $this->statistics->groups($filter, $dimension, StatisticsProvider::DEFAULT_GROUP_LIMIT);
        $table = $groups->value;
        if (!$table instanceof GroupTable) {
            return $this->render('@VivaceMessengerInsight/unavailable.html.twig', ['action' => 'list'])->setStatusCode(Response::HTTP_SERVICE_UNAVAILABLE);
        }
        $response = new StreamedResponse(fn () => $this->statisticsCsv->write($table, 'php://output', $sort));
        ExportResponse::headers($response, ExportFormat::Csv->contentType(), StatisticsExport::filename($dimension));

        return $response;
    }

    /**
     * @param list<string> $sections
     *
     * @return array<string, mixed>
     */
    private function sectionData(array $sections): array
    {
        $data = [
            'can_list' => $this->permissions->granted(InsightRoles::EXECUTION_LIST),
            'can_view' => $this->permissions->granted(InsightRoles::EXECUTION_VIEW),
            'has_transports' => $this->live->hasTransports(),
            'has_workers' => $this->live->hasWorkers(),
            'has_schedules' => null !== $this->schedules,
            'now' => new \DateTimeImmutable(),
        ];
        foreach ($sections as $section) {
            if ('kpis' === $section) {
                $data['transports'] ??= $this->live->transports(); // the count boxes of the key figures
            }
            $data[$section] = match ($section) {
                'kpis' => $this->live->kpis(),
                'throughput' => $this->live->throughput(),
                'workers' => $this->safely(fn (): mixed => $this->live->workers()),
                'transports' => $this->live->transports(),
                'failures' => $this->live->latest(true),
                'latest' => $this->live->latest(false),
                'schedules' => $this->scheduleData(),
                default => null,
            };
        }

        return $data;
    }

    /**
     * Schedules with their tasks, pauses and latest runs, and the offered actions (role and capability).
     *
     * @return array<string, mixed>
     */
    private function scheduleData(): array
    {
        try {
            $views = $this->schedules?->inspect() ?? [];
        } catch (\Throwable) {
            return ['ok' => false];
        }
        $runs = [];
        $trigger = [];
        foreach ($views as $view) {
            try {
                $runs[$view->name] = $this->history?->runs($view->name, null, self::RUN_HISTORY_LIMIT) ?? [];
            } catch (\Throwable) {
                $runs[$view->name] = null; // history unavailable: shown as such, not as "no runs"
            }
            foreach ($view->tasks as $task) {
                $trigger[$view->name.'|'.$task->id] = $this->trigger?->taskCapability($task);
            }
        }
        $pause = $this->pauses?->capability();
        // conditions independent of the task (trigger enabled, guarded bus, lock store, lease): without them no task
        // offers the trigger, and the reason is shown once instead of an action that can only be refused
        $base = $this->trigger?->baseCapability();

        return [
            'ok' => true,
            'views' => $views,
            'runs' => $runs,
            'can_pause' => null !== $pause && $pause->isSupported() && $this->permissions->granted(InsightRoles::PAUSE),
            'pause' => $pause,
            'can_trigger' => null !== $base && $base->isSupported() && $this->permissions->granted(InsightRoles::TRIGGER),
            'trigger_base' => $base,
            'trigger' => $trigger,
        ];
    }

    /**
     * A failing live source is shown as unavailable, never as empty.
     *
     * @param \Closure(): mixed $read
     *
     * @return array{ok: bool, value: mixed}
     */
    private function safely(\Closure $read): array
    {
        try {
            return ['ok' => true, 'value' => $read()];
        } catch (\Throwable) {
            return ['ok' => false, 'value' => null];
        }
    }

    /**
     * Whether an operation is offered on a transport: the role and the capability (a role never re-enables it).
     *
     * @param 'retry'|'remove' $operation
     *
     * @return array{offered: bool, capability: ?\Vivace\MessengerInsightBundle\Transport\Capability}
     */
    private function operation(string $operation, string $transport, string $role): array
    {
        $capability = $this->messages?->capability($operation, $transport);

        return ['offered' => null !== $capability && $capability->isSupported() && $this->permissions->granted($role), 'capability' => $capability];
    }
}
