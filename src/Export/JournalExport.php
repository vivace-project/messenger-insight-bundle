<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Export;

use Psr\Log\LoggerInterface;
use Vivace\MessengerInsightBundle\Audit\ActionContext;
use Vivace\MessengerInsightBundle\Audit\AuditNotDurable;
use Vivace\MessengerInsightBundle\Audit\AuditWriter;
use Vivace\MessengerInsightBundle\Read\AuditLog;
use Vivace\MessengerInsightBundle\Read\ExecutionFilter;
use Vivace\MessengerInsightBundle\Read\ExecutionRepository;
use Vivace\MessengerInsightBundle\Tracking\Time;

/**
 * Execution exports (CSV, JSON, XLSX) and audit exports (CSV, JSON), audit-first [tech-decisions/TD-053].
 *
 * start*() validates and checks the row limit with a bounded count of the rows existing at that moment (later rows are
 * not part of the export): an empty result and a result above the limit of the format are refused before any audit entry (a result above the limit is exported only as an explicitly accepted,
 * marked limited export of the newest rows). Then one summary audit entry is stored durably; without it no export
 * starts. The returned ExportRun streams the rows in keyset batches and completes the audit entry. Exports contain
 * the list columns, every id, the error class and message, but never a payload, handler results or error details,
 * also for users with the payload right. The filters are the validated filters of the list (the windows of expensive
 * filters apply).
 *
 * The caller authorizes (backend: export role and CSRF); the actor comes from a trusted ActionContext.
 */
final class JournalExport
{
    private readonly bool $xlsx;

    /**
     * @param ?string $temporaryDirectory parent directory of the temporary XLSX files (default: the system temp directory)
     * @param ?bool   $xlsxAvailable      whether XLSX can be written (default: openspout/openspout and ext-zip are installed)
     */
    public function __construct(
        private readonly ExecutionRepository $executions,
        private readonly AuditWriter $audit,
        private readonly ExportLimits $limits,
        private readonly ?AuditLog $auditLog = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?string $temporaryDirectory = null,
        ?bool $xlsxAvailable = null,
    ) {
        $this->xlsx = $xlsxAvailable ?? XlsxWriter::available();
    }

    public function limit(ExportFormat $format): int
    {
        return $this->limits->of($format);
    }

    /**
     * Whether journal executions can be exported in this format: XLSX only with openspout/openspout and ext-zip.
     */
    public function supports(ExportFormat $format): bool
    {
        return ExportFormat::Xlsx !== $format || $this->xlsx;
    }

    /**
     * The formats of the execution export with their row limits, in menu order.
     *
     * @return array<string, int>
     */
    public function executionFormats(): array
    {
        $formats = [];
        foreach (ExportFormat::cases() as $format) {
            if ($this->supports($format)) {
                $formats[$format->value] = $this->limits->of($format);
            }
        }

        return $formats;
    }

    /**
     * @throws ExportRefused
     */
    public function startExecutions(ExecutionFilter $filter, ExportFormat $format, ActionContext $context, bool $acceptLimit = false): ExportRun
    {
        if (!$this->supports($format)) {
            throw new ExportRefused('format_not_supported');
        }
        $limit = $this->limits->of($format);
        $upTo = $this->executions->maxId(); // the counted set: later rows never push a counted row out
        $matched = $this->executions->countUpTo($filter, $limit, $upTo);
        $limited = self::checkLimit($matched, $limit, $acceptLimit);
        $actionId = $this->begin('execution_export', $context, $format, $limit, $limited, ['filter' => $filter->toQuery()]);

        return new ExportRun($actionId, $format, self::filename('executions', $format, $limited ? $limit : null), $limit, $limited, fn (): \Generator => $this->executions->exportRows($filter, $limit, $upTo), $this->audit, $this->logger, $this->temporaryDirectory);
    }

    /**
     * @param array{from?: ?\DateTimeImmutable, until?: ?\DateTimeImmutable, actions?: list<string>, actor?: ?string, sources?: list<string>, statuses?: list<string>, target_type?: ?string, target?: ?string, trace?: ?string} $filter
     *
     * @throws ExportRefused
     */
    public function startAudit(array $filter, ExportFormat $format, ActionContext $context, bool $acceptLimit = false): ExportRun
    {
        if (ExportFormat::Xlsx === $format || null === $this->auditLog) {
            throw new ExportRefused('format_not_supported');
        }
        $log = $this->auditLog;
        $limit = $this->limits->of($format);
        $upTo = $log->maxId(); // the export's own entry and later entries are not part of it
        $matched = $log->countUpTo($filter, $limit, $upTo);
        $limited = self::checkLimit($matched, $limit, $acceptLimit);
        $summary = array_map(static fn (mixed $v): mixed => $v instanceof \DateTimeInterface ? $v->format(\DATE_ATOM) : $v, $filter);
        $actionId = $this->begin('audit_export', $context, $format, $limit, $limited, ['filter' => $summary]);

        return new ExportRun($actionId, $format, self::filename('audit', $format, $limited ? $limit : null), $limit, $limited, static fn (): \Generator => $log->exportRows($filter, $limit, $upTo), $this->audit, $this->logger, $this->temporaryDirectory);
    }

    private static function checkLimit(int $matched, int $limit, bool $acceptLimit): bool
    {
        if (0 === $matched) {
            throw new ExportRefused('empty');
        }
        if ($matched > $limit && !$acceptLimit) {
            throw new ExportRefused('limit_exceeded', $limit);
        }

        return $matched > $limit;
    }

    /**
     * @param array<string, mixed> $details
     */
    private function begin(string $action, ActionContext $context, ExportFormat $format, int $limit, bool $limited, array $details): string
    {
        try {
            return $this->audit->begin($action, $context, 'export', $format->value, null, ['format' => $format->value, 'limit' => $limit, 'limited' => $limited] + $details);
        } catch (AuditNotDurable) {
            throw new ExportRefused('audit_not_durable');
        } catch (\Throwable $e) {
            $this->logger?->error('Messenger Insight export refused: the audit entry could not be stored.', ['error_category' => $e::class]);

            throw new ExportRefused('audit_unavailable');
        }
    }

    /**
     * A limited export says so in its file name.
     */
    private static function filename(string $subject, ExportFormat $format, ?int $limited): string
    {
        return \sprintf('messenger-insight-%s-%s%s.%s', $subject, Time::now()->format('Ymd\THis\Z'), null === $limited ? '' : '-newest-'.$limited, $format->value);
    }
}
