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
use Symfony\Component\Uid\Uuid;
use Vivace\AdminBundle\Controller\CRUDController;
use Vivace\MessengerInsightBundle\Audit\ActionSource;
use Vivace\MessengerInsightBundle\Audit\AuditEntry;
use Vivace\MessengerInsightBundle\Backend\Controller\ExportResponse;
use Vivace\MessengerInsightBundle\Backend\Security\Permissions;
use Vivace\MessengerInsightBundle\Backend\View\ExportView;
use Vivace\MessengerInsightBundle\Backend\View\ResultView;
use Vivace\MessengerInsightBundle\Export\ExportFormat;
use Vivace\MessengerInsightBundle\Export\ExportRefused;
use Vivace\MessengerInsightBundle\Export\JournalExport;
use Vivace\MessengerInsightBundle\Read\AuditLog;
use Vivace\MessengerInsightBundle\Read\InvalidFilter;
use Vivace\MessengerInsightBundle\Read\LiveData;

/**
 * Read-only list (default window 30 days, exact filters, keyset) and detail of the audit. Nothing here writes.
 *
 * @extends CRUDController<AuditEntry>
 *
 * @internal
 */
final class AuditAdminController extends CRUDController
{
    public const array STATUSES = ['pending', 'success', 'partial', 'failed', 'unknown'];
    private const int MAX_TEXT = 255;
    private const int DEFAULT_DAYS = 30;

    public function __construct(
        private readonly AuditLog $audit,
        private readonly string $timezone,
        private readonly LiveData $live,
        private readonly JournalExport $exports,
        private readonly Permissions $permissions,
    ) {
    }

    /**
     * Audit-first CSV/JSON export of the filtered audit list (POST with CSRF, own export right); the admin stays
     * read-only. Details are the stored, bounded and filtered details.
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
        try {
            foreach (array_keys($query) as $key) {
                if (!\in_array($key, ['from', 'until', 'action', 'source', 'status', 'actor', 'target_type', 'target', 'trace'], true)) {
                    throw new InvalidFilter((string) $key, 'unknown_parameter');
                }
            }
            $filter = $this->filter($query);
        } catch (InvalidFilter) {
            return $this->redirect($this->admin->generateUrl('list', $query), Response::HTTP_SEE_OTHER); // the list shows the refused filter
        }
        if (null === $format || ExportFormat::Xlsx === $format) {
            return $this->refuseExport($request, $query, 'invalid_format');
        }
        try {
            $run = $this->exports->startAudit($filter, $format, $this->permissions->actionContext(), $accept);
        } catch (ExportRefused $e) {
            if ('limit_exceeded' === $e->reason) {
                return $this->view('@VivaceMessengerInsight/export/limit.html.twig', [
                    'action' => 'list',
                    'format' => $format->value,
                    'limit' => $e->limit,
                    'fields' => $query + ['format' => $format->value, 'accept_limit' => '1'],
                    'target' => $this->admin->generateUrl('export'),
                    'back' => $this->admin->generateUrl('list', $query),
                ]);
            }

            return $this->refuseExport($request, $query, $e->reason);
        } catch (DbalException) {
            return $this->view('@VivaceMessengerInsight/unavailable.html.twig', ['action' => 'list'])->setStatusCode(Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return ExportResponse::of($run);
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

    public function listAction(Request $request): Response
    {
        $this->admin->checkAccess('list');
        $query = $request->query->all();
        $cursor = \is_string($query['cursor'] ?? null) ? $query['cursor'] : null;
        $rawLimit = $query['limit'] ?? null;
        $limit = is_numeric($rawLimit) && \in_array((int) $rawLimit, ExecutionAdmin::PAGE_SIZES, true) ? (int) $rawLimit : 50;
        unset($query['cursor'], $query['limit']);
        $error = null;
        $page = null;
        try {
            if (null !== $rawLimit && '' !== $rawLimit && (string) $limit !== $rawLimit) {
                throw new InvalidFilter('limit', 'invalid_value');
            }
            foreach (array_keys($query) as $key) {
                if (!\in_array($key, ['from', 'until', 'action', 'source', 'status', 'actor', 'target_type', 'target', 'trace'], true)) {
                    throw new InvalidFilter((string) $key, 'unknown_parameter');
                }
            }
            $filter = $this->filter($query);
            $page = $this->audit->list($filter, $cursor, $limit);
        } catch (InvalidFilter $e) {
            $error = ['field' => $e->field, 'reason' => $e->reason];
            $filter = [];
        } catch (DbalException) {
            return $this->view('@VivaceMessengerInsight/unavailable.html.twig', ['action' => 'list'])->setStatusCode(Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return $this->view('@VivaceMessengerInsight/audit/list.html.twig', [
            'action' => 'list',
            'filter' => $filter,
            'query' => $query,
            'error' => $error,
            'page' => $page,
            'limit' => $limit,
            'statuses' => self::STATUSES,
            'sources' => array_map(static fn (ActionSource $s): string => $s->value, ActionSource::cases()),
            'can_view' => $this->admin->hasAccess('detail'),
            'can_export' => $this->admin->hasAccess('export'),
            'export' => ['token' => ExportView::TOKEN, 'limits' => ['csv' => $this->exports->limit(ExportFormat::Csv), 'json' => $this->exports->limit(ExportFormat::Json)]],
        ]);
    }

    public function detailAction(string $entry): Response
    {
        $this->admin->checkAccess('detail');
        try {
            $item = $this->audit->find($entry);
        } catch (DbalException) {
            return $this->view('@VivaceMessengerInsight/unavailable.html.twig', ['action' => 'list'])->setStatusCode(Response::HTTP_SERVICE_UNAVAILABLE);
        }
        if (null === $item) {
            throw $this->createNotFoundException();
        }

        // a target is linked only when its page exists (optional integrations): no link to a missing page
        return $this->view('@VivaceMessengerInsight/audit/detail.html.twig', ['action' => 'detail', 'entry' => $item, 'has_transports' => $this->live->hasTransports(), 'has_schedules' => $this->live->hasSchedules()]);
    }

    /**
     * @param array<array-key, mixed> $query
     *
     * @return array{from?: ?\DateTimeImmutable, until?: ?\DateTimeImmutable, actions?: list<string>, actor?: ?string, sources?: list<string>, statuses?: list<string>, target_type?: ?string, target?: ?string, trace?: ?string}
     *
     * @throws InvalidFilter
     */
    private function filter(array $query): array
    {
        $zone = new \DateTimeZone($this->timezone);
        $filter = [];
        $from = $this->time($query, 'from', $zone);
        $until = $this->time($query, 'until', $zone);
        if (null === $from && null === $until) {
            // from the start of the day 30 days ago: stable within a day, so that the keyset cursor stays valid
            $from = new \DateTimeImmutable('today', $zone)->modify('-'.self::DEFAULT_DAYS.' days');
        }
        if (null !== $from && null !== $until && $until <= $from) {
            throw new InvalidFilter('until', 'until_not_after_from');
        }
        $filter['from'] = $from;
        $filter['until'] = $until;
        foreach (['action' => 'actions', 'source' => 'sources', 'status' => 'statuses'] as $key => $target) {
            $values = $query[$key] ?? [];
            $values = \is_string($values) ? [$values] : $values;
            if (!\is_array($values) || \count($values) > 50) {
                throw new InvalidFilter($key, 'not_a_list');
            }
            $list = [];
            foreach ($values as $value) {
                if (!\is_string($value) || \strlen($value) > self::MAX_TEXT) {
                    throw new InvalidFilter($key, 'invalid_value');
                }
                if ('' !== $value) {
                    $list[] = $value;
                }
            }
            if ('source' === $key && array_any($list, static fn (string $v): bool => null === ActionSource::tryFrom($v))) {
                throw new InvalidFilter($key, 'invalid_value');
            }
            if ('status' === $key && array_any($list, static fn (string $v): bool => !\in_array($v, self::STATUSES, true))) {
                throw new InvalidFilter($key, 'invalid_value');
            }
            $filter[$target] = $list;
        }
        foreach (['actor' => 'actor', 'target_type' => 'target_type', 'target' => 'target'] as $key => $target) {
            $value = $query[$key] ?? null;
            if (null === $value || '' === $value) {
                continue;
            }
            if (!\is_string($value) || mb_strlen($value) > self::MAX_TEXT || !mb_check_encoding($value, 'UTF-8')) {
                throw new InvalidFilter($key, 'invalid_text');
            }
            $filter[$target] = $value;
        }
        $trace = $query['trace'] ?? null;
        if (null !== $trace && '' !== $trace) {
            if (!\is_string($trace) || !Uuid::isValid($trace)) {
                throw new InvalidFilter('trace', 'invalid_uuid');
            }
            $filter['trace'] = $trace;
        }

        return $filter;
    }

    /**
     * @param array<array-key, mixed> $query
     *
     * @throws InvalidFilter
     */
    private function time(array $query, string $key, \DateTimeZone $zone): ?\DateTimeImmutable
    {
        $value = $query[$key] ?? null;
        if (null === $value || '' === $value) {
            return null;
        }
        if (\is_string($value)) {
            foreach (['Y-m-d\TH:i:s', 'Y-m-d\TH:i', 'Y-m-d'] as $format) {
                $time = \DateTimeImmutable::createFromFormat('!'.$format, $value, $zone);
                if (false !== $time && $time->format($format) === $value) {
                    return $time;
                }
            }
        }

        throw new InvalidFilter($key, 'invalid_time');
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
}
