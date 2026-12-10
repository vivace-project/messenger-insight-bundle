<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;

/**
 * The consolidated public API: every public service is available by its class through dependency injection (no
 * container-public id needed), and the set of classes without an internal mark is exactly the documented API.
 *
 * Proves [test-plan/TM-84]
 */
#[Group('scheduler')]
final class PublicApiTest extends InsightTestCase
{
    /** The public read and action services, the exports and the pruner, by class. */
    public const array SERVICES = [
        \Vivace\MessengerInsightBundle\Read\ExecutionRepository::class,
        \Vivace\MessengerInsightBundle\Read\AuditLog::class,
        \Vivace\MessengerInsightBundle\Statistics\StatisticsProvider::class,
        \Vivace\MessengerInsightBundle\Statistics\StatisticsSnapshots::class,
        \Vivace\MessengerInsightBundle\Worker\WorkerRegistry::class,
        \Vivace\MessengerInsightBundle\Transport\QueueInspector::class,
        \Vivace\MessengerInsightBundle\Flow\FlowResolver::class,
        \Vivace\MessengerInsightBundle\Scheduling\ScheduleInspector::class,
        \Vivace\MessengerInsightBundle\Scheduling\ScheduleHistoryProvider::class,
        \Vivace\MessengerInsightBundle\Audit\AuditRepository::class,
        \Vivace\MessengerInsightBundle\Action\MessageActions::class,
        \Vivace\MessengerInsightBundle\Action\ExecutionDeletion::class,
        \Vivace\MessengerInsightBundle\Scheduling\PauseManager::class,
        \Vivace\MessengerInsightBundle\Scheduling\TaskTrigger::class,
        \Vivace\MessengerInsightBundle\Retention\JournalPruner::class,
        \Vivace\MessengerInsightBundle\Export\JournalExport::class,
        \Vivace\MessengerInsightBundle\Export\StatisticsExport::class,
    ];

    /** Every class of src without an internal mark (services, DTOs, enums, events, stamps, attributes, interfaces). */
    private const string PUBLIC_CLASSES = 'Action/ActionResult Action/ActionStatus Action/BatchItem Action/BatchResult Action/ExecutionDeletion Action/MessageActions Attribute/CaptureHandlerResults Attribute/CapturePayload Attribute/Label Attribute/Tags Attribute/Tracked Attribute/Untracked Audit/ActionContext Audit/ActionSource Audit/AuditEntry Audit/AuditRepository Backend/Admin/AuditAdmin Backend/Admin/ExecutionAdmin Backend/Security/InsightRoles VivaceMessengerInsightBundle Doctrine/UtcDateTimeMsType Doctrine/UtcDateTimeSecondType Event/AdministrativeActionCompletedEvent Event/ExecutionRecordedEvent Event/JournalPrunedEvent Event/MessageRemovedEvent Event/MessageRetriedEvent Event/SchedulePausedEvent Event/ScheduleResumedEvent Event/ScheduleTriggeredEvent Export/ExportFormat Export/ExportLimits Export/ExportRefused Export/ExportResult Export/ExportRun Export/JournalExport Export/StatisticsExport Flow/Flow Flow/FlowNode Flow/FlowResolver Journal/Execution Journal/ExecutionMode Journal/Outcome Locking/LockStoreInfo Metadata/LabelResolverInterface Metadata/TagResolverInterface Privacy/CaptureContext Privacy/CaptureType Privacy/DataRedactorInterface Privacy/NullDataRedactor Read/AuditLog Read/ExecutionDetail Read/ExecutionFilter Read/ExecutionListItem Read/ExecutionPage Read/ExecutionRepository Read/InvalidCursor Read/InvalidFilter Read/Period Read/ReadAccess Read/RelatedExecutions Retention/InvalidPruneRequest Retention/JournalPruner Retention/PruneRequest Retention/PruneResult Retention/PruneScope Scheduling/ConcurrentPauseChange Scheduling/PauseDecision Scheduling/PauseManager Scheduling/PauseRow Scheduling/PauseStoreUnavailable Scheduling/RunView Scheduling/ScheduleHistoryProvider Scheduling/ScheduleInspector Scheduling/SchedulePause Scheduling/ScheduleView Scheduling/TaskTrigger Scheduling/TaskView Stamp/AttemptStamp Stamp/CaptureHandlerResultsStamp Stamp/CapturePayloadStamp Stamp/EnqueueStamp Stamp/ImportedMetadataStamp Stamp/InsightStampInterface Stamp/LabelStamp Stamp/ManualRetryStamp Stamp/ScheduleRunStamp Stamp/ScheduleTaskIdStamp Stamp/TagsStamp Stamp/TraceStamp Stamp/TrackedStamp Stamp/UntrackedStamp Statistics/Bucket Statistics/GroupRow Statistics/GroupTable Statistics/Kpis Statistics/Measure Statistics/Series Statistics/Snapshot Statistics/StatisticsProvider Statistics/StatisticsSnapshots Transport/Capability Transport/CountResult Transport/CountState Transport/FailureLookupResult Transport/MessageListing Transport/MessageSummary Transport/QueueInspector Transport/TransportInfo Worker/DeliveryOutcome Worker/RegistryState Worker/WorkerActivity Worker/WorkerFreshness Worker/WorkerList Worker/WorkerRegistry Worker/WorkerView';

    public function testEveryPublicServiceIsAvailableByItsClass(): void
    {
        $this->bootApp([]);
        foreach (self::SERVICES as $class) {
            self::assertInstanceOf($class, $this->service('mi_test.api.'.$class), $class);
        }
    }

    public function testOnlyTheDocumentedClassesArePublic(): void
    {
        $public = [];
        $root = \dirname(__DIR__, 2).'/src/';
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            \assert($file instanceof \SplFileInfo);
            $source = (string) file_get_contents($file->getPathname());
            $header = preg_split('/^(?:final |abstract |readonly |enum |interface |trait |class )/m', $source, 2)[0] ?? '';
            if (!str_contains($header, '@internal')) {
                $public[] = substr($file->getPathname(), \strlen($root), -4);
            }
        }
        $expected = explode(' ', self::PUBLIC_CLASSES);
        sort($expected); // the order of the list does not depend on the vendor name
        sort($public);
        self::assertSame($expected, $public, 'a new public class is documented and added here, or marked @internal');
    }
}
