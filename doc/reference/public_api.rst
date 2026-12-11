Developer API
=============

Besides the backend and the commands, you can use the bundle from your own
code: mark messages with attributes and stamps, add label and tag resolvers
and a redactor, read the journal, run the administrative actions and listen
to the events of the bundle. This chapter lists these extension points and
services and the rules your code must follow.

What Is Public
--------------

Get the services of the bundle through dependency injection by class
(autowiring). Service ids, and whether a service is public in the container,
are no API. Classes marked ``@internal``, such as implementations, commands,
controllers, writers and the classes of the doctor, may change without
notice.

The public API consists of the attributes, stamps, interfaces, services,
DTOs, enums and events named on this page, and the configuration keys.
Changes to it follow Semantic Versioning. Before version 1.0, a minor
version may contain incompatible changes; the release notes list them. The
formats of stamps and ``x-insight-*`` headers follow the rules for rolling
deployments below in every version. The contents of the cache pools,
the report channel of parallel workers and its data, local stamps and the
Twig fragments of the backend are no public API. The bundle has no REST or
GraphQL API.

Extension Points
----------------

Attributes and Stamps
~~~~~~~~~~~~~~~~~~~~~

The attributes in ``Vivace\MessengerInsightBundle\Attribute`` apply to a
message class, the stamps in ``Vivace\MessengerInsightBundle\Stamp`` to one
dispatch. :doc:`Tracking </reference/tracking>` explains them:

+-------------------------------------------+-----------------------------------------------------+
| Attribute or stamp                        | Purpose                                             |
+===========================================+=====================================================+
| ``#[Tracked]``, ``TrackedStamp``          | Track the message; with ``sync: true`` also when it |
|                                           | is handled synchronously                            |
+-------------------------------------------+-----------------------------------------------------+
| ``#[Untracked]``, ``UntrackedStamp``      | Do not track it; with ``onlyWithoutHandler: true``  |
|                                           | only when it has no handler                         |
+-------------------------------------------+-----------------------------------------------------+
| ``#[Label]``, ``LabelStamp``              | Its label                                           |
+-------------------------------------------+-----------------------------------------------------+
| ``#[Tags]``, ``TagsStamp``                | Its tags                                            |
+-------------------------------------------+-----------------------------------------------------+
| ``#[CapturePayload]``,                    | Capture its payload, or never with ``false``        |
| ``CapturePayloadStamp``                   |                                                     |
+-------------------------------------------+-----------------------------------------------------+
| ``#[CaptureHandlerResults]``,             | Capture its handler results, or never with          |
| ``CaptureHandlerResultsStamp``            | ``false``                                           |
+-------------------------------------------+-----------------------------------------------------+
| ``ScheduleTaskIdStamp``                   | The explicit id of a scheduler task                 |
+-------------------------------------------+-----------------------------------------------------+
| ``TraceStamp``                            | The trace of the message; the bundle adds it, you   |
|                                           | can read it                                         |
+-------------------------------------------+-----------------------------------------------------+

Every stamp of the bundle implements
``Vivace\MessengerInsightBundle\Stamp\InsightStampInterface``. No stamp of the
bundle is inherited by follow-up messages.

Label and Tag Resolvers
~~~~~~~~~~~~~~~~~~~~~~~

Services that implement
``Vivace\MessengerInsightBundle\Metadata\LabelResolverInterface`` or
``Vivace\MessengerInsightBundle\Metadata\TagResolverInterface`` add labels
and tags for any message. With autoconfiguration they are registered
automatically; their tags ``vivace_messenger_insight.label_resolver`` and
``vivace_messenger_insight.tag_resolver`` accept a ``priority``. A resolver
that throws an exception is skipped. :doc:`Tracking </reference/tracking>`
shows an example.

The Redactor
~~~~~~~~~~~~

Before anything is stored or published, the bundle passes payloads, handler
results, error data, labels and tags to the service
``Vivace\MessengerInsightBundle\Privacy\DataRedactorInterface``. The default,
``NullDataRedactor``, returns the data unchanged. Replace it with your own
implementation to apply your privacy rules::

    // src/Insight/InsightRedactor.php
    namespace App\Insight;

    use Vivace\MessengerInsightBundle\Privacy\CaptureContext;
    use Vivace\MessengerInsightBundle\Privacy\CaptureType;
    use Vivace\MessengerInsightBundle\Privacy\DataRedactorInterface;

    final class InsightRedactor implements DataRedactorInterface
    {
        public function redact(mixed $data, CaptureContext $context): mixed
        {
            if (CaptureType::Payload === $context->type && \is_array($data)) {
                unset($data['iban'], $data['password']);
            }

            return $data;
        }
    }

.. code-block:: yaml

    # config/services.yaml
    services:
        Vivace\MessengerInsightBundle\Privacy\DataRedactorInterface: '@App\Insight\InsightRedactor'

``CaptureContext`` names the kind of data (a ``CaptureType`` such as
``payload``, ``handler_result``, ``exception``, ``label`` or ``tags``), the
message class, the handler class, the transport and the bus. Exception data arrives as an array with the keys ``class``,
``message``, ``code``, ``file``, ``line`` and ``trace`` (frames without
arguments), labels as a string, tags as a list of strings. If your redactor
throws an exception, the bundle omits the affected data; it never stores it
unfiltered. See :doc:`Security and Privacy </reference/security>`.

Configuration
~~~~~~~~~~~~~

The configuration is part of the API, including the explicit release of
senders the bundle cannot classify itself
(``transports.retry_declared_async_transports``, see
:doc:`Transports and Actions </reference/transports>`).

Read Services
-------------

The read services never return payloads, handler results or error details
in lists. The filters of the backend, its expensive filters and their period
limits apply to them as well (see :doc:`The Backend </reference/backend>`).

+----------------------------------------+--------------------------------------------------------------+
| Class                                  | Purpose                                                      |
+========================================+==============================================================+
| ``Read\ExecutionRepository``           | ``list(ExecutionFilter, ?cursor, limit)``: a page of         |
|                                        | executions (``ExecutionPage``) with a keyset cursor, 1 to    |
|                                        | 500 rows; ``latest()``; ``find(executionId, ReadAccess)``:   |
|                                        | the detail, with the payload only for                        |
|                                        | ``ReadAccess::withPayload()``; ``related()``: at most 200    |
|                                        | related executions with a flag when there are more;          |
|                                        | ``countUpTo()``; ``exportRows()``: the export projection in  |
|                                        | keyset batches.                                              |
+----------------------------------------+--------------------------------------------------------------+
| ``Read\ExecutionFilter``               | The validated filter of lists, statistics and exports.       |
|                                        | ``fromQuery(array, now, zone)`` builds it from request       |
|                                        | parameters; an invalid value throws ``InvalidFilter`` with   |
|                                        | the field and the reason.                                    |
+----------------------------------------+--------------------------------------------------------------+
| ``Read\AuditLog``                      | The audit list with exact filters and a keyset cursor;       |
|                                        | ``find(actionId)`` with the bounded details;                 |
|                                        | ``countUpTo()``; ``exportRows()``.                           |
+----------------------------------------+--------------------------------------------------------------+
| ``Audit\AuditRepository``              | ``find(actionId)`` and ``latest(limit)`` through the ORM,    |
|                                        | read only.                                                   |
+----------------------------------------+--------------------------------------------------------------+
| ``Statistics\StatisticsProvider``      | ``kpis()``, ``series()`` and ``groups()`` from the journal,  |
|                                        | with the filter of the list; root-tag groups for at most 24  |
|                                        | hours.                                                       |
+----------------------------------------+--------------------------------------------------------------+
| ``Statistics\StatisticsSnapshots``     | The same figures through the shared snapshots: a time to     |
|                                        | live, recomputation by one process at a time, and the states |
|                                        | out of date and unavailable.                                 |
+----------------------------------------+--------------------------------------------------------------+
| ``Worker\WorkerRegistry``              | ``list(limit)``: the observed workers with the state of the  |
|                                        | registry (``ok``, ``incomplete``, ``index_missing`` or       |
|                                        | ``unavailable``).                                            |
+----------------------------------------+--------------------------------------------------------------+
| ``Transport\QueueInspector``           | ``transports()``; ``transport()`` (a ``TransportInfo`` with  |
|                                        | its capabilities); ``count()`` (a ``CountResult``; only the  |
|                                        | state ``ok`` carries a number); ``list()``; ``find()``;      |
|                                        | ``payload()``; ``findFailures(traceId)``.                    |
+----------------------------------------+--------------------------------------------------------------+
| ``Flow\FlowResolver``                  | ``forExecution()`` and ``forCorrelation()``: the bounded     |
|                                        | flow of correlation and causation.                           |
+----------------------------------------+--------------------------------------------------------------+
| ``Scheduling\ScheduleInspector``       | Schedules, tasks, effective task ids and next regular dates; |
|                                        | it never calls message factories.                            |
+----------------------------------------+--------------------------------------------------------------+
| ``Scheduling\ScheduleHistoryProvider`` | The observed runs of a schedule or task from the journal;    |
|                                        | their completeness is unknown.                               |
+----------------------------------------+--------------------------------------------------------------+

All class names are relative to ``Vivace\MessengerInsightBundle\``.

Action Services
---------------

The action services perform the administrative actions with the same rules
as the backend and the commands: capability check, lock with a recheck, a
durable audit entry before the change, and a typed result.

+----------------------------------+--------------------------------------------------------------------------------+
| Class                            | Purpose                                                                        |
+==================================+================================================================================+
| ``Action\MessageActions``        | ``retry()``, ``remove()``, ``retryBatch()``, ``removeBatch()`` and             |
|                                  | ``capability()`` for stored transport messages.                                |
+----------------------------------+--------------------------------------------------------------------------------+
| ``Action\ExecutionDeletion``     | ``delete()`` and ``deleteBatch()`` (at most 100) of executions in the journal. |
+----------------------------------+--------------------------------------------------------------------------------+
| ``Scheduling\PauseManager``      | ``pause()``, ``resume()``, ``resumeAll()``, ``orphanPauses()``,                |
|                                  | ``resumeOrphans()`` and ``capability()``.                                      |
+----------------------------------+--------------------------------------------------------------------------------+
| ``Scheduling\TaskTrigger``       | ``trigger()`` of a task: at most 100 messages; when the task generates more,   |
|                                  | nothing is sent.                                                               |
+----------------------------------+--------------------------------------------------------------------------------+
| ``Retention\JournalPruner``      | ``prune(PruneRequest, ActionContext): PruneResult``: the retention and manual  |
|                                  | pruning (see :doc:`Retention and Pruning </reference/retention>`).             |
+----------------------------------+--------------------------------------------------------------------------------+
| ``Export\JournalExport``         | ``startExecutions(ExecutionFilter, ExportFormat, ActionContext, acceptLimit)`` |
|                                  | and ``startAudit(...)`` return an ``ExportRun`` whose ``writeTo(target)``      |
|                                  | streams the file; a refusal throws ``ExportRefused`` with its reason.          |
+----------------------------------+--------------------------------------------------------------------------------+
| ``Export\StatisticsExport``      | ``write(GroupTable, target, sort)``: the CSV of a group table, without audit   |
|                                  | entry.                                                                         |
+----------------------------------+--------------------------------------------------------------------------------+

The Action Context
~~~~~~~~~~~~~~~~~~

Every protected action needs an ``Audit\ActionContext`` with the identifier
of the actor, the ``ActionSource`` (``Backend``, ``Cli`` or ``Api``) and an
optional reason. The actor has 1 to 255 printable characters, the reason at
most 255 characters.

.. caution::

    The action services authorize nothing. Your controller, command or other
    code checks the rights of the user before it calls them, and builds the
    ``ActionContext`` from a trusted source, such as the authenticated user
    or a fixed system identifier, never from request data.

Results
~~~~~~~

The results are typed:

* ``ActionResult`` and ``BatchResult``: the ``ActionStatus`` of the change
  (``success``, ``failed``, ``partial``, ``unknown``, ``not_found`` or
  ``not_processed``), the ``reason``, the ``actionId`` of the audit entry, the
  ``auditStatus`` (``null`` when the action was refused before the audit
  entry, ``pending`` when the final update of the audit entry failed) and
  ``duplicatePossible``;
* ``PruneResult``: the deleted executions per outcome, the deleted audit
  entries, the batches, the protected runs, ``complete`` and the audit
  status;
* ``ExportResult``: the rows, whether the export was limited, and the audit
  status.

A result is never repeated automatically. ``partial`` and ``unknown`` mean
that the outcome is not confirmed; check the transport before you act
again.

Example
~~~~~~~

::

    // src/Maintenance/NightlyMaintenance.php
    namespace App\Maintenance;

    use Psr\Log\LoggerInterface;
    use Vivace\MessengerInsightBundle\Audit\ActionContext;
    use Vivace\MessengerInsightBundle\Audit\ActionSource;
    use Vivace\MessengerInsightBundle\Retention\JournalPruner;
    use Vivace\MessengerInsightBundle\Retention\PruneRequest;

    final class NightlyMaintenance
    {
        public function __construct(
            private readonly JournalPruner $pruner,
            private readonly LoggerInterface $logger,
        ) {
        }

        public function run(): void
        {
            // authorized by the application; the actor is a fixed system identifier
            $result = $this->pruner->prune(
                new PruneRequest(),
                new ActionContext('app:maintenance', ActionSource::Api),
            );

            if (!$result->isSuccessful()) {
                // nothing was repeated automatically
                $this->logger->warning('Pruning failed: {reason}', ['reason' => $result->reason]);
            }
        }
    }

Events
------

The bundle dispatches these events through the event dispatcher of your
application. All are in the namespace ``Vivace\MessengerInsightBundle\Event``:

+----------------------------------------+--------------------------------------------------------------+
| Event                                  | Dispatched when                                              |
+========================================+==============================================================+
| ``ExecutionRecordedEvent``             | An execution was stored in the journal; never before, and    |
|                                        | never when the insert failed. Carries the ids, the class,    |
|                                        | the outcome, the mode, transport, bus, label, tags, finish   |
|                                        | time, run time and error class.                              |
+----------------------------------------+--------------------------------------------------------------+
| ``MessageRetriedEvent``                | A manual retry succeeded: the copy was sent and the original |
|                                        | removed. A successful send is no successful handler.         |
+----------------------------------------+--------------------------------------------------------------+
| ``MessageRemovedEvent``                | A remove succeeded, confirmed by a renewed read.             |
+----------------------------------------+--------------------------------------------------------------+
| ``ScheduleTriggeredEvent``             | A manual trigger completed, with its status and the number   |
|                                        | of sent messages. It is an event of the bundle, not a native |
|                                        | scheduler event.                                             |
+----------------------------------------+--------------------------------------------------------------+
| ``SchedulePausedEvent``                | A pause was created, updated or renewed.                     |
+----------------------------------------+--------------------------------------------------------------+
| ``ScheduleResumedEvent``               | A pause was removed, also in a batch or an orphan cleanup.   |
+----------------------------------------+--------------------------------------------------------------+
| ``JournalPrunedEvent``                 | A prune run completed; not for a dry run or a refusal.       |
+----------------------------------------+--------------------------------------------------------------+
| ``AdministrativeActionCompletedEvent`` | Any audited administrative operation completed, a single     |
|                                        | action or a batch, with its status, reason, audit status and |
|                                        | ``duplicatePossible``. Not for refusals before the audit     |
|                                        | entry.                                                       |
+----------------------------------------+--------------------------------------------------------------+

The events are best effort. An exception of a listener is caught and
logged; it changes neither a confirmed result nor a completed audit entry,
and nothing is repeated because of it. Do not use the events for business
steps that must not be lost. Keep listeners fast:
``ExecutionRecordedEvent`` runs in the worker. The events carry only filtered,
bounded data, never message objects, payloads, handler results, error
messages or exported rows.

Rolling Deployments
-------------------

During a rolling deployment, old and new workers consume the same transports,
so a message sent by one version may be handled by another. The stamps of
the bundle that travel with a message therefore follow a strict format rule:

* stamp classes keep their names;
* their fields are never removed, renamed or retyped;
* a new field always has a default.

A newer version ignores unknown fields and gives missing optional fields
their default; the tracking ignores invalid values and never trusts them.
With the PHP serializer, this also holds for missing or damaged fields. With
the Symfony serializer, the native denormalization applies: a stamp header
with a missing required field or a wrong type makes the whole message
undecodable. Compatible versions never write such headers, and with the
``native`` policy, the stamp headers come from your own application. The
representation of the stamps in the first release is kept as a test
fixture, and every later version must decode it.

``interop`` transports exchange only the ``x-insight-*`` headers of contract
version 1, and unknown headers are ignored; ``none`` transports carry no data
of the bundle at all (see :doc:`Transports and Actions </reference/transports>`).
