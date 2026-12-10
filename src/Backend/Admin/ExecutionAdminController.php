<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Backend\Admin;

use Doctrine\DBAL\Exception as DbalException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Vivace\AdminBundle\Controller\CRUDController;
use Vivace\MessengerInsightBundle\Action\ExecutionDeletion;
use Vivace\MessengerInsightBundle\Backend\Controller\ExportResponse;
use Vivace\MessengerInsightBundle\Backend\Security\InsightRoles;
use Vivace\MessengerInsightBundle\Backend\Security\Permissions;
use Vivace\MessengerInsightBundle\Backend\View\ExportView;
use Vivace\MessengerInsightBundle\Backend\View\ResultView;
use Vivace\MessengerInsightBundle\Export\ExportFormat;
use Vivace\MessengerInsightBundle\Export\ExportRefused;
use Vivace\MessengerInsightBundle\Export\JournalExport;
use Vivace\MessengerInsightBundle\Flow\FlowResolver;
use Vivace\MessengerInsightBundle\Journal\Execution;
use Vivace\MessengerInsightBundle\Read\ExecutionFilter;
use Vivace\MessengerInsightBundle\Read\ExecutionRepository;
use Vivace\MessengerInsightBundle\Read\FilterOptions;
use Vivace\MessengerInsightBundle\Read\InvalidFilter;
use Vivace\MessengerInsightBundle\Read\ReadAccess;
use Vivace\MessengerInsightBundle\Read\RelatedExecutions;
use Vivace\MessengerInsightBundle\Transport\QueueInspector;

/**
 * Keyset list, detail, failure search and the audit-first deletions of the execution admin. Every action checks its
 * role of the admin; the stored payload additionally needs the payload right; deletions are POST with a
 * CSRF token and a confirmation step.
 *
 * @extends CRUDController<Execution>
 *
 * @internal
 */
final class ExecutionAdminController extends CRUDController
{
    public const string DELETE_TOKEN = 'vivace_messenger_insight_execution_delete';

    public function __construct(
        private readonly ExecutionRepository $executions,
        private readonly FilterOptions $options,
        private readonly ExecutionDeletion $deletion,
        private readonly ?FlowResolver $flows,
        private readonly ?QueueInspector $queues,
        private readonly Permissions $permissions,
        private readonly string $timezone,
        private readonly JournalExport $exports,
    ) {
    }

    /**
     * Audit-first export of the filtered list (POST with CSRF). The filter is validated like the list; an empty result
     * and a result above the limit of the format start nothing (the latter shows the limit page with the explicit
     * choice of a limited export of the newest rows). Never payloads, handler results or error details.
     */
    public function exportAction(Request $request): Response
    {
        $this->admin->checkAccess('list');
        $this->admin->checkAccess('export');
        if (!$this->isCsrfTokenValid(ExportView::TOKEN, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
        $query = $request->request->all();
        $format = ExportFormat::tryFrom(\is_string($query['format'] ?? null) ? $query['format'] : '');
        $accept = '1' === ($query['accept_limit'] ?? null);
        unset($query['_token'], $query['format'], $query['accept_limit']);
        if (null === $format || !$this->exports->supports($format)) {
            return $this->refuseExport($request, $query, 'invalid_format');
        }
        try {
            $filter = ExecutionFilter::fromQuery($query, new \DateTimeImmutable(), new \DateTimeZone($this->timezone));
        } catch (InvalidFilter) {
            return $this->redirect($this->admin->generateUrl('list', $query), Response::HTTP_SEE_OTHER); // the list shows the refused filter
        }
        try {
            $run = $this->exports->startExecutions($filter, $format, $this->permissions->actionContext(), $accept);
        } catch (ExportRefused $e) {
            if ('limit_exceeded' === $e->reason) {
                return $this->view('@VivaceMessengerInsight/export/limit.html.twig', [
                    'action' => 'list',
                    'format' => $format->value,
                    'limit' => $e->limit,
                    'fields' => $filter->toQuery() + ['format' => $format->value, 'accept_limit' => '1'],
                    'target' => $this->admin->generateUrl('export'),
                    'back' => $this->admin->generateUrl('list', $filter->toQuery()),
                ]);
            }

            return $this->refuseExport($request, $filter->toQuery(), $e->reason);
        } catch (DbalException) {
            return $this->unavailable();
        }

        return ExportResponse::of($run);
    }

    public function listAction(Request $request): Response
    {
        $this->admin->checkAccess('list');
        $query = $request->query->all();
        $cursor = \is_string($query['cursor'] ?? null) ? $query['cursor'] : null;
        $rawLimit = $query['limit'] ?? null;
        $limit = is_numeric($rawLimit) && \in_array((int) $rawLimit, ExecutionAdmin::PAGE_SIZES, true) ? (int) $rawLimit : ExecutionRepository::DEFAULT_LIMIT;
        $columns = $query['columns'] ?? null; // 'all': the optional columns worker, bus, deployment and memory
        unset($query['cursor'], $query['limit'], $query['columns']);
        $error = null;
        $page = null;
        try {
            if (null !== $rawLimit && '' !== $rawLimit && (string) $limit !== $rawLimit) {
                throw new InvalidFilter('limit', 'invalid_value'); // a page size other than 25, 50 or 100 is refused visibly
            }
            if (null !== $columns && '' !== $columns && 'all' !== $columns) {
                throw new InvalidFilter('columns', 'invalid_value');
            }
            $filter = ExecutionFilter::fromQuery($query, new \DateTimeImmutable(), new \DateTimeZone($this->timezone));
            $page = $this->executions->list($filter, $cursor, $limit);
        } catch (InvalidFilter $e) {
            // rejected visibly, never ignored: the list stays empty until the filter is corrected
            $error = ['field' => $e->field, 'reason' => $e->reason];
            $filter = null;
        } catch (DbalException) {
            return $this->unavailable();
        }

        return $this->view('@VivaceMessengerInsight/execution/list.html.twig', [
            'action' => 'list',
            'filter' => $filter,
            'query' => $query,
            'error' => $error,
            'page' => $page,
            'limit' => $limit,
            'columns' => 'all' === $columns ? 'all' : null,
            'page_sizes' => ExecutionAdmin::PAGE_SIZES,
            'can_view' => $this->admin->hasAccess('detail'),
            'can_delete' => $this->admin->hasAccess('batch_remove'),
            'can_export' => $this->admin->hasAccess('export'),
            'export' => ['token' => ExportView::TOKEN, 'limits' => $this->exports->executionFormats()],
            'token' => self::DELETE_TOKEN,
            'options' => $this->filterOptions(),
        ]);
    }

    public function detailAction(string $execution): Response
    {
        $this->admin->checkAccess('detail');
        $access = $this->permissions->readAccess();
        try {
            $detail = $this->executions->find($execution, $access);
            if (null === $detail) {
                throw $this->createNotFoundException();
            }
            $summary = $detail->summary;
            $related = [
                'trace' => $this->executions->related(RelatedExecutions::TRACE, $summary->traceId),
                'same_message' => '' === $detail->messageId ? null : $this->executions->related(RelatedExecutions::MESSAGE, $detail->messageId),
                'run' => null === $summary->scheduleRunId ? null : $this->executions->related(RelatedExecutions::RUN, $summary->scheduleRunId),
                'flow' => '' === $detail->correlationId ? null : $this->flows?->forExecution($summary->executionId),
            ];
        } catch (DbalException) {
            return $this->unavailable();
        }

        return $this->view('@VivaceMessengerInsight/execution/detail.html.twig', $related + [
            'action' => 'detail',
            'detail' => $detail,
            'can_delete' => $this->admin->hasAccess('remove'),
            'can_search' => null !== $this->queues && $this->permissions->granted(InsightRoles::VIEW) && \in_array($summary->outcome, ['failed', 'retrying'], true),
            'can_list' => $this->admin->hasAccess('list'),
        ]);
    }

    /**
     * The targeted failure search: at most 500 loaded messages per failure transport; matches and completeness are
     * reported separately; a match is no authorization, no lock and no find of a later action.
     */
    public function failuresAction(string $execution): Response
    {
        $this->admin->checkAccess('detail');
        $this->permissions->require(InsightRoles::VIEW);
        try {
            $detail = $this->executions->find($execution, ReadAccess::withoutPayload());
        } catch (DbalException) {
            return $this->unavailable();
        }
        if (null === $detail || null === $this->queues) {
            throw $this->createNotFoundException();
        }

        return $this->view('@VivaceMessengerInsight/execution/failures.html.twig', [
            'action' => 'detail',
            'detail' => $detail,
            'lookup' => $this->queues->findFailures($detail->summary->traceId),
        ]);
    }

    public function removeAction(Request $request, string $execution): Response
    {
        $this->admin->checkAccess('remove');
        if (!$request->isMethod('POST')) {
            try {
                $detail = $this->executions->find($execution, ReadAccess::withoutPayload());
            } catch (DbalException) {
                return $this->unavailable();
            }
            if (null === $detail) {
                throw $this->createNotFoundException();
            }

            return $this->view('@VivaceMessengerInsight/execution/delete.html.twig', ['action' => 'detail', 'items' => [$detail->summary], 'ids' => [$execution], 'batch' => false, 'token' => self::DELETE_TOKEN]);
        }
        $this->requireToken($request);
        $result = $this->deletion->delete($execution, $this->permissions->actionContext());

        return $this->finish($request, ResultView::action('execution_delete', $execution, $result));
    }

    public function batchRemoveAction(Request $request): Response
    {
        $this->admin->checkAccess('batch_remove');
        $this->requireToken($request);
        $raw = $request->request->all()['ids'] ?? [];
        $ids = \is_array($raw) ? array_values(array_filter($raw, static fn (mixed $id): bool => \is_string($id) && \strlen($id) <= 36)) : [];
        if (!\is_array($raw) || \count($ids) !== \count($raw) || \count($ids) > ExecutionDeletion::BATCH_LIMIT) {
            throw $this->createAccessDeniedException('Invalid selection.');
        }
        if ([] === $ids) {
            return $this->redirectToExecutions();
        }
        if (!$request->request->getBoolean('confirmed')) {
            return $this->view('@VivaceMessengerInsight/execution/delete.html.twig', ['action' => 'list', 'items' => [], 'ids' => $ids, 'batch' => true, 'token' => self::DELETE_TOKEN]);
        }
        $result = $this->deletion->deleteBatch($ids, $this->permissions->actionContext());

        return $this->finish($request, ResultView::batch('execution_delete', null, $result));
    }

    /**
     * @param array<array-key, mixed> $query
     */
    private function refuseExport(Request $request, array $query, string $reason): Response
    {
        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add(ResultView::FLASH, ExportView::refused($reason));
        }

        $params = [];
        foreach ($query as $key => $value) {
            if (\is_string($key)) {
                $params[$key] = $value;
            }
        }

        return $this->redirect($this->admin->generateUrl('list', $params), Response::HTTP_SEE_OTHER);
    }

    private function requireToken(Request $request): void
    {
        if (!$this->isCsrfTokenValid(self::DELETE_TOKEN, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
    }

    /**
     * @param array<string, mixed> $result
     */
    private function finish(Request $request, array $result): Response
    {
        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add(ResultView::FLASH, $result);
        }

        return $this->redirectToExecutions();
    }

    private function redirectToExecutions(): Response
    {
        return $this->redirect($this->admin->generateUrl('list'), Response::HTTP_SEE_OTHER);
    }

    /**
     * Renders with the admin and its layout as explicit parameters (the Twig globals of the Vivace admin are not available
     * once Twig was used in the same container, e.g. for sub-requests).
     *
     * @param array<string, mixed> $parameters
     */
    private function view(string $template, array $parameters): Response
    {
        return $this->render($template, $parameters + ['admin' => $this->admin, 'base_template' => $this->admin->getTemplateRegistry()->getTemplate('layout')]);
    }

    /**
     * The journal cannot be read: a controlled page (503), never an implicit empty list.
     */
    private function unavailable(): Response
    {
        return $this->view('@VivaceMessengerInsight/unavailable.html.twig', ['action' => 'list'])->setStatusCode(Response::HTTP_SERVICE_UNAVAILABLE);
    }

    /**
     * @return array<string, list<string>>
     */
    private function filterOptions(): array
    {
        try {
            return $this->options->all();
        } catch (\Throwable) {
            return []; // suggestions only: the filter stays usable as free text
        }
    }
}
