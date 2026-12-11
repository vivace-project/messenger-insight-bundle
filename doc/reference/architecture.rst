Architecture
============

Messenger Insight does two different things: it observes your message
processing, and it lets authorized users intervene in it. The two are built
on opposite rules. Observation is fail-open: it never stops your processing,
it limits its delays with time budgets and a circuit breaker, and it rather
loses a record than blocks a handler. Intervention is audit first: every
change is recorded durably before it happens, and an action that cannot be
made safe is disabled.

This chapter explains how the parts of the bundle work together. Where a rule
is not obvious, one sentence gives the reason.
Some classes of the bundle are named here to make the flow easier to follow;
those that are not listed in :doc:`Developer API </reference/public_api>`,
such as the middleware and the listeners, are internal and may change.

Overview
--------

The bundle plugs into Symfony Messenger only through its public extension
points: middleware, events, stamps, receivers, serializers of single
transports and schedule providers. It registers its middleware with the
native ``messenger.middleware`` tag on every bus and never changes the order
of your own middleware.

.. code-block:: text

     your code
         |  dispatch()
         v
     +----------------------------------------------------------------+
     | bus: DispatchMiddleware      TraceStamp, dispatch frame        |
     +----------------------------------------------------------------+
         |  send: EnqueueStamp, label and tag redaction,
         |        stamp policy of the transport (native, interop, none)
         v
     [ transport ]
         |
         v
     +----------------------------------------------------------------+
     | worker (messenger:consume), receiving process                  |
     |   WorkerMessageReceivedEvent    delivery context, received_at  |
     |                                                                |
     |   executing process: the same process, or an executor of       |
     |   --concurrency that reports back through a cache pool         |
     |     TrackingMiddleware          execution id, attempt, label,  |
     |                                 tags, optional payload         |
     |     HandlerStartingEvent,       started_at, run time, memory,  |
     |     HandlerSuccess/FailureEvent optional handler results       |
     |                                                                |
     |   WorkerMessageHandledEvent,    outcome: handled, retrying,    |
     |   WorkerMessageFailedEvent      failed                         |
     +----------------------------------------------------------------+
         |  one INSERT per execution on the journal connection
         v
     +----------------------------------------------------------------+
     | journal: messenger_execution, messenger_audit,                 |
     |          messenger_schedule_pause                              |
     +----------------------------------------------------------------+
         ^                                    ^
         | read services                      | action services:
         |                                    | lock, audit, change
     backend, blocks, console commands, exports, your own code

The parts and their tasks:

=====================  ========================================================
Part                   Task
=====================  ========================================================
Tracking               Observes dispatches, deliveries and handler runs and
                       builds one execution per observed handler run.
Journal                Writes the executions into ``messenger_execution`` on
                       a connection of its own.
Report channel         Carries the observations of executor processes back to
                       their worker under native process concurrency.
Stamp policies         Decide which Insight data crosses a transport.
Read services          Lists, details, flows, statistics, worker and transport
                       inspection. They never change anything.
Action services        Retry, remove, deletion, pause, trigger, pruning and
                       exports. The only way to a change, always audited.
Worker registry        The observed workers, kept in a cache pool.
Scheduler integration  Run ids, pauses and manual triggers of native schedules.
Doctor                 Checks the installation without side effects.
Backend and console    Consumers of the read and action services.
=====================  ========================================================

The database holds only the three tables of the journal, described in
`The Journal`_. Everything that changes quickly lives in Symfony Cache pools:
the worker registry, the statistics snapshots, the report channel, the
transport counts and the process-local pause cache. Symfony Lock coordinates
the processes: the index of the worker registry, the administrative actions,
the prune runs and the recomputation of statistics.

The Execution Model
-------------------

Executions, Attempts and Traces
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

An **execution** is one observed run of the handlers of a delivery: one row in
``messenger_execution``, written once when the outcome is known, whatever the
number of handlers. An execution begins with the first actual handler start,
because only a handler that has started proves that business work happened. These cases create no execution and count no
attempt:

* a message without a handler, a message that cannot be decoded and a
  failure of a middleware before the handlers;
* storing a message in a native outbox and relaying it to its target;
* the relay step of a scheduler message and a scheduler run suppressed by a
  pause;
* messages that are not tracked (see `Where Tracking Hooks In`_).

The one exception is a duplicate that the native inbox positively detected:
it is recorded as ``skipped``, with ``skip_reason`` ``inbox_duplicate`` and
without an attempt. Only the native decision of the
inbox counts; without it, nothing is guessed.

An **attempt** is one business attempt to process a message. The
``AttemptStamp`` counts the attempts of one delivery branch from 1: right
before the handlers run, the attempt becomes the last valid attempt plus one,
and the envelope then carries exactly one valid ``AttemptStamp``. There is no
global counter and no attempt registry; the count travels with the message. Automatic retries and manual retries continue the
count: attempt 1 ``retrying``, attempt 2 ``retrying``, attempt 3 ``failed``,
a manual retry from the failure transport becomes attempt 4.

A **trace** groups the attempts of one logical message. The ``TraceStamp``
holds a UUIDv7 and the time of the original dispatch; it is created at the
first dispatch and kept by every retry. A message that a handler dispatches is
a new message with a trace of its own: no Insight stamp implements
``PropagatedStampInterface``, so follow-up messages inherit nothing. They relate to their cause through the native
message, correlation and causation ids, which exist only when your
application enables ``framework.messenger.identity_stamps``; the bundle takes
them over but never enables them. When one message is
sent to several transports, every branch keeps the trace, as far as the
policy of its transport lets it through, and counts its attempts on its own.

Outcomes
~~~~~~~~

Every execution has one outcome. It describes what Messenger did, not what
your business code achieved:

``handled``
    The processing was observed as successful, including the commit of the
    transaction that Messenger manages. This is no promise that every side
    effect became durable.
``retrying``
    The attempt failed and Messenger scheduled a further automatic retry.
``failed``
    The attempt failed and no further automatic retry was scheduled: the
    message went to the failure transport or was rejected.
``skipped``
    A positively detected inbox duplicate. No attempt, no handler.

A handler can succeed while its execution is ``retrying`` or ``failed``, for
example when the commit after the handler fails. The outcome of an execution
is never rewritten: a retry is a new execution.

No Artificial Data and No Exactly-Once
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

The journal contains only what was observed. Unknown, negative or
contradictory values stay empty and are never shown as 0. No attempt is
invented and no execution is completed by guessing. This has consequences
that the bundle accepts instead of hiding:

* A process that dies (out of memory, ``SIGKILL``, host crash) leaves no
  execution of the running attempt.
* When the native retry or failure sender throws, the final listener of the
  bundle is not reached and the execution can be missing; a later delivery of
  an older envelope can repeat an attempt number.
* A journal that is not reachable loses the executions of that time.

Messenger Insight gives no exactly-once guarantee, neither for your
processing nor for its records. The
:doc:`Limitations and Operation </reference/limitations>` chapter lists all
known limits.

Where Tracking Hooks In
-----------------------

The Capture Points
~~~~~~~~~~~~~~~~~~

Tracking uses these native capture points:

+----------------------------------+--------------------------------------------------------------+
| Capture point                    | What happens                                                 |
+==================================+==============================================================+
| ``DispatchMiddleware``, the      | Adds the ``TraceStamp`` at the original dispatch, opens a    |
| outer Insight middleware of      | dispatch frame with a snapshot of the transaction levels of  |
| every bus                        | your Doctrine connections, claims a received delivery for    |
|                                  | the executing process and finishes synchronous executions    |
|                                  | after the whole stack, including the commit. A dispatch that |
|                                  | is only routed to a transport creates no execution.          |
+----------------------------------+--------------------------------------------------------------+
| ``SendMessageToTransportsEvent`` | Redacts and validates ``LabelStamp`` and ``TagsStamp``       |
|                                  | before every send. Adds the ``EnqueueStamp`` with the queue  |
|                                  | time for direct sends and outbox relays, not when a message  |
|                                  | is only stored in an outbox.                                 |
+----------------------------------+--------------------------------------------------------------+
| ``WorkerMessageReceivedEvent``   | Creates the delivery context in the receiving process:       |
|                                  | receive time, transport, worker and the tracking decision.   |
|                                  | No execution yet.                                            |
+----------------------------------+--------------------------------------------------------------+
| ``TrackingMiddleware``, after    | Opens the execution: execution id (UUIDv7), attempt, label   |
| ``send_message``, ``inbox`` and  | and tags, queue times and, if enabled, the captured payload. |
| ``chain``, before                |                                                              |
| ``handle_message``               |                                                              |
+----------------------------------+--------------------------------------------------------------+
| ``HandlerStartingEvent``,        | Per handler: start and end, monotonic run time, indicative   |
| ``HandlerSuccessEvent``,         | memory delta, error class and, if enabled, the handler       |
| ``HandlerFailureEvent``          | result. The first handler start sets ``started_at``.         |
+----------------------------------+--------------------------------------------------------------+
| ``WorkerMessageFailedEvent``,    | Adds the ``AttemptStamp`` when an exception lost the         |
| before the native retry listener | envelope of the attempt, and the ``EnqueueStamp`` of the     |
|                                  | coming retry.                                                |
+----------------------------------+--------------------------------------------------------------+
| ``WorkerMessageFailedEvent``,    | Records ``retrying`` or ``failed``.                          |
| after the native retry and       |                                                              |
| failure forwarding               |                                                              |
+----------------------------------+--------------------------------------------------------------+
| ``WorkerMessageHandledEvent``,   | Records ``handled``, or ``skipped`` for an inbox duplicate.  |
| after the native listeners       |                                                              |
+----------------------------------+--------------------------------------------------------------+
| ``SyncMessageFailedEvent``       | Records the retry decision of a ``sync://`` transport.       |
+----------------------------------+--------------------------------------------------------------+

Only the order relative to the native listeners and middleware is part of the
design; the listener priorities are internal.

The Tracking Decision
~~~~~~~~~~~~~~~~~~~~~

Worker processing is tracked by default (``tracking.async: true``), synchronous
processing is not (``tracking.sync: false``). The decision follows fixed
priorities: the kill switch, then explicit dispatch stamps (``TrackedStamp``,
``UntrackedStamp``), then the attributes of the concrete message class, then
inherited attributes of parent classes and interfaces, then the
configuration. The capture of payloads and handler
results is a separate decision: it is off by default, and an explicit
``false`` wins over every ``true``. Your ``DataRedactorInterface`` service
sees every captured value before it is stored or published, and the capture
limits can only be lowered.

Contexts and Execution Models
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

Every observation belongs to a concrete delivery: a delivery context in the
receiving process and a stack of dispatch frames in the executing process.
Nothing is matched by message id, trace id or object identity, so nested and
parallel dispatches cannot mix. The supported
execution models are sequential workers, native process concurrency
(``messenger:consume --concurrency``), direct synchronous dispatches,
``sync://`` transports and the sequential native failure retry. Threads of
``ext-parallel``, foreign execution strategies and overlapping fibres of your
own are not confirmed.

A synchronous execution inside a transaction of an enclosing dispatch on the
same Doctrine connection is finished only when that dispatch ends, so that
``handled`` includes the commit; its own run time and ``finished_at`` are
frozen at its own end. Transactions that your
handlers open themselves, or that are opened outside the bus, are not
observed.

Time Measurements
~~~~~~~~~~~~~~~~~

All times are stored in UTC with millisecond precision. Each value is
measured where it can be observed: queue times in the receiving process,
handler times in the executing process.

=====================  ========================================================
Value                  Meaning
=====================  ========================================================
``dispatched_at``      The original dispatch (``TraceStamp``).
``queued_at``          The start of the last relevant send into the business
                       target transport (last valid ``EnqueueStamp``); on an
                       ``interop`` transport the encode time before the send.
                       Not confirmed by the broker.
``available_at``       ``queued_at`` plus the effective delay.
``received_at``        The receive by the worker.
``started_at``         The first actual handler start.
``finished_at``        The end of the own processing, including the own
                       commit; not the time of the INSERT.
``wait_ms``            ``received_at`` minus ``queued_at``.
``queue_latency_ms``   ``received_at`` minus ``available_at``: a planned delay
                       is not counted as backlog.
``run_ms``             The own processing time, measured with a monotonic
                       clock.
``memory_peak``        The indicative memory peak of the executing process.
=====================  ========================================================

A value that is negative, contradictory or not reliably known stays empty. Differences between hosts depend on their clock
synchronization.

The Journal
-----------

Its Own Connection
~~~~~~~~~~~~~~~~~~

The journal writes on a Doctrine connection of its own, so that a journal
write never joins a business transaction and never rolls back with one. With ``journal.connection: auto`` (the default), the
bundle derives the connection ``messenger_insight_journal`` from the
connection of the entity manager ``journal.entity_manager``: same driver,
credentials, server version and driver options, but without logging,
profiling, persistent connections, replicas and wrapper class, and with
auto-commit. An explicitly configured connection is used as configured, but
it must be dedicated: the container build fails when it is the connection of
an entity manager or of another Doctrine connection, persistent, without
auto-commit or a primary/read-replica connection.

Three Tables
~~~~~~~~~~~~

The journal consists of exactly three tables:

``messenger_execution``
    One row per execution.
``messenger_schedule_pause``
    One row per paused schedule or task.
``messenger_audit``
    One row per administrative operation.

There is no trace, delivery, run, attempt or aggregate table, and no foreign
key between the three tables, so that their retention stays independent. The
bundle prepends its XML mapping into the entity manager; your application
creates the tables with its own migrations. The mapping serves your
migrations and the admins of the backend; the journal writes and the lists and details
of executions use plain DBAL.

Timestamps use the DBAL type ``vivace_insight_datetime_ms``, UTC with
milliseconds in a ``DATETIME(3)`` column, without changing the date types of
your application; the end of a pause uses
``vivace_insight_datetime_s`` to the second. Durations are ``BIGINT``
milliseconds. Every text column has an explicit collation: ``utf8mb4_bin``
for identifiers and tags, ``utf8mb4_unicode_ci`` for readable texts such as
labels and error messages. The doctor compares the
physical columns and indexes with the mapping, independently of your
migration diffs.

Fail-Open Writes
~~~~~~~~~~~~~~~~

The internal ``ExecutionRecorder`` writes one INSERT per execution, in
auto-commit mode, when the outcome is known:

* It never writes while the journal connection is inside a transaction.
* The journal connection has time budgets: 2 seconds to connect, 5 seconds per
  read and 2 seconds of InnoDB lock wait (``journal.timeouts``). They apply
  per operation, through a DBAL driver middleware of this connection only.
* After a deadlock, a lock wait timeout or a connection lost during the
  INSERT, it repeats the INSERT at most once, with the same execution id.
* A circuit breaker opens after three consecutive journal failures. For
  30 seconds, no INSERT is tried; then one probe decides whether it closes or
  stays open. The breaker is local to the process, and the executions of that
  time are dropped, not buffered.
* Every failure is caught, counted and logged in the ``messenger_insight``
  channel with technical ids only, throttled. Nothing reaches your handler or
  your worker.

The time budgets limit every single operation, not the total duration of a
write.

Ambiguous Commits
~~~~~~~~~~~~~~~~~

An INSERT in auto-commit mode is its own transaction. When the connection is
lost while the INSERT runs, the commit may or may not have happened. The
recorder resolves this case without guessing:

#. It reconnects and repeats the INSERT once, with the same execution id.
#. If the first INSERT was committed, the repetition hits the unique key on
   ``execution_id``. The recorder then reads the existing row and accepts it
   only when trace, attempt, message class and outcome are its own.
#. If this verification gets no answer, the record is dropped and counted.

A failed connect before the INSERT is not ambiguous: nothing was sent, and
nothing is repeated. An execution is therefore never written twice and never
reported as written without proof.

Deletions follow the same principle in the other direction: when the
connection is lost during a ``DELETE`` of the prune command or of a deletion
in the backend, its outcome is unknown, it is never repeated, and the result
names only the confirmed deletions.

Parallel Workers: The Report Channel
------------------------------------

With ``messenger:consume --concurrency``, the receiving process hands each
delivery to an executor process. The receiving process observes the receive
and the outcome; the handlers run in the executor. Local stamps that the
executor adds do not travel back to the receiving process, so the executor
reports its observations through a cache pool instead. This report channel is the only way between the two
processes; the bundle has no IPC of its own.

.. code-block:: text

     receiving process                        executor process
     -----------------                        ----------------
     WorkerMessageReceivedEvent
       delivery context with a
       delivery id                  ------->  claims the delivery
                                              TrackingMiddleware, handlers
                                              publishes the report under
                                    <-------  the delivery id
                                              (tracking.report_cache_pool)
     WorkerMessageHandledEvent or
     WorkerMessageFailedEvent
       takes, validates and deletes
       the report, records the
       execution

#. The receiving process creates the delivery context with a random delivery
   id. The id is never stored and never put into a transport.
#. The executor claims the delivery, measures the handlers and, after its own
   end, on success and on failure, publishes a report under the delivery id
   in ``tracking.report_cache_pool`` (``cache.messenger_insight.reports``, a
   filesystem pool by default). The report expires ``tracking.report_ttl``
   seconds (300) after it was written.
#. After the native outcome event, the receiving process takes the report,
   validates it strictly (same delivery id, known version, types, sizes, and
   captured data only as the policy of its own delivery allows), deletes it
   and records the execution with the observed outcome.

A report is bounded, structured, versioned and redacted data: no message
objects, no exception objects, no services. Its
encoded size is limited to ``tracking.report_max_bytes`` (256 KiB, can only be
lowered); a report that is too large loses its payload first, then its
handler results, and is otherwise not published.
The error details of a failure come from the native exception in the
receiving process and are redacted there.

A missing report is no proof that no handler ran. Without a report, the receiving process records a
reduced execution only when a ``HandlerFailedException`` proves that a
handler ran: attempt, handler names, handler status and error class, with
empty measurements. Without such a proof, for example a success while the
pool was not available, it records nothing and counts the delivery as
unclassified in the worker counters. Damaged or foreign reports are refused
and never assigned to another delivery.

The pool must be shared by the receiving process and its executors, which run
on the same host: a filesystem pool works when they share the cache
directory, and a Redis pool works as well.
Sequential workers never use the report channel.
Cache failures never change the native processing.

The logical worker is the receiving process: executors get no entry in the
worker registry, and executions name the worker as
``host:receiving-pid>executor-pid``.

Stamps and Transport Policies
-----------------------------

The Stamps of the Bundle
~~~~~~~~~~~~~~~~~~~~~~~~

Every stamp of the bundle implements
``Vivace\MessengerInsightBundle\Stamp\InsightStampInterface``. The transport
policies and the defensive decoding recognize them by this interface.

+--------------------------------------+------------------------+---------------------------------+
| Stamps                               | Set by                 | Transport                       |
+======================================+========================+=================================+
| ``TraceStamp``, ``AttemptStamp``,    | the bundle             | transportable                   |
| ``EnqueueStamp``,                    |                        |                                 |
| ``ManualRetryStamp``,                |                        |                                 |
| ``ScheduleRunStamp``,                |                        |                                 |
| ``ImportedMetadataStamp``            |                        |                                 |
+--------------------------------------+------------------------+---------------------------------+
| ``LabelStamp``, ``TagsStamp``,       | your code              | transportable                   |
| ``TrackedStamp``,                    |                        |                                 |
| ``UntrackedStamp``,                  |                        |                                 |
| ``CapturePayloadStamp``,             |                        |                                 |
| ``CaptureHandlerResultsStamp``,      |                        |                                 |
| ``ScheduleTaskIdStamp``              |                        |                                 |
+--------------------------------------+------------------------+---------------------------------+
| the delivery, execution context and  | the bundle             | local, never sent               |
| action stamps                        |                        |                                 |
+--------------------------------------+------------------------+---------------------------------+

For the trace and the attempt, the last valid stamp counts; invalid values
are ignored, never trusted. Labels, tags, tracking and capture stamps follow
their own priorities, and stamps of other libraries are never changed. A stamp is no proof of origin: reserved tags such as
``schedule`` or ``retry:manual`` come only from the integration responsible
for them, never from your stamps, attributes or resolvers, and a ``ScheduleRunStamp`` that your code adds to a
dispatch is removed, so that no code can fake a scheduler run.

The transportable stamps keep their class names and fields across versions,
with an explicit serialized form that ignores unknown fields. The
:doc:`Rolling Deployments </cookbook/recipe_rolling_deployments>` recipe
explains what this means for old and new workers on the same transports.

The Three Policies
~~~~~~~~~~~~~~~~~~

``transports.stamp_mode`` and ``transports.overrides.<name>.stamp_mode``
decide per transport which Insight data crosses it. There are exactly three
modes:

``native`` (default)
    Insight stamps travel as native stamps. The serializer of the transport
    is not touched.
``interop``
    Insight data crosses the transport only as ``x-insight-*`` headers of the
    native ``InteropSerializer``. The bundle builds a copy of it per transport
    with its own header mapper and removes Insight stamp headers in both
    directions, incoming before the native decoding. Headers of other
    producers are taken over only with ``interop.accept_headers``; they are
    unauthenticated observation data.
``none``
    No Insight stamp and no Insight header crosses the transport, in either
    direction: first send, retries, failure forwarding, outbox relay and
    redispatch alike. Every delivery over this boundary starts a new trace
    with attempt 1.

Only transports with ``interop`` or ``none`` are decorated; a ``native``
transport keeps its serializer. The policy of the transport that actually
sends or receives decides, and an outbox takes over ``none`` from its target.
The policy serializer sits inside the native signing and claim-check
serializers: Insight data is removed before a message is signed, a signature
is verified on the unchanged data before the policy filters, and the bundle
adds no signing obligation of its own.

These boundaries also hold with the kill switch: ``none`` and the defensive
decoding of ``interop`` transports stay active, only the export and import of
headers stop.
:doc:`Transports and Actions </reference/transports>` describes the header
contract, and the :doc:`Interop </cookbook/recipe_interop>` recipe shows a
configuration.

Read Services and Action Services
---------------------------------

The core of the bundle knows no class of the Vivace admin. The backend, the dashboard
blocks, the console commands and your own code all use the same public
services, which you get by autowiring their class (all class names below are
relative to ``Vivace\MessengerInsightBundle\``). They come in two kinds.

**Read services** never change anything:

* ``Read\ExecutionRepository``: keyset lists, details, related executions and
  export rows, with the validated ``Read\ExecutionFilter`` that lists,
  statistics and exports share;
* ``Read\AuditLog`` and ``Audit\AuditRepository``: the audit entries;
* ``Statistics\StatisticsProvider`` and ``Statistics\StatisticsSnapshots``:
  key figures, series and groups;
* ``Worker\WorkerRegistry``, ``Transport\QueueInspector``,
  ``Flow\FlowResolver``, ``Scheduling\ScheduleInspector`` and
  ``Scheduling\ScheduleHistoryProvider``.

Lists read a narrow DBAL projection in keyset order (``finished_at``, ``id``),
without ``COUNT`` and ``OFFSET``, and never contain payloads, handler results
or error details. Filters
that need a scan of text, such as a label or a tag path, require a time window
of at most seven days.

**Action services** are the only way to a change, and there is no unprotected
variant of them:

* ``Action\MessageActions``: retry and remove of stored transport messages;
* ``Action\ExecutionDeletion``: deletion of executions from the journal;
* ``Scheduling\PauseManager`` and ``Scheduling\TaskTrigger``: pause, resume
  and manual trigger of scheduler tasks;
* ``Retention\JournalPruner``: retention and pruning;
* ``Export\JournalExport``: exports of executions and audit entries.

An action service needs an ``Audit\ActionContext`` with the actor, the source
(``backend``, ``cli`` or ``api``) and an optional reason. It authorizes
nothing itself: the backend checks the roles and the CSRF token, the console
commands trust whoever can run them, and your code authorizes before it
calls. All callers get the same rules and the same typed results. A result is
never repeated automatically, and the events of the bundle are dispatched
after the change, best effort. :doc:`Developer API </reference/public_api>`
lists the methods and events.

Administrative Actions
----------------------

Audit First
~~~~~~~~~~~

Before an action changes anything, it stores a ``pending`` entry in
``messenger_audit``, on the journal connection and in auto-commit mode, so
that the entry is durable and independent of any transaction. Without this
entry, nothing changes. After the change, the entry gets its final status; if
that update fails, the entry stays ``pending`` and the change is not repeated. Refusals before the audit entry change nothing and
leave no entry. The result of an action and the state of its audit entry are
reported separately. Exports follow the same rule: their summary entry is
stored before the first byte is written.

Locks with Recheck and Lease
~~~~~~~~~~~~~~~~~~~~~~~~~~~~

Actions lock through Symfony Lock, with the store named in ``locking.store``
and one namespace for all locks of an installation. A retry or remove locks
the canonical native id of the message, waiting at most 2 seconds, or
0.2 seconds per item of a batch. Under the lock, the
action loads the message again through the selected receiver, checks that the
stored id equals the requested one and changes only that envelope.

Before every further step that changes something, the action confirms that it
still owns the lock and renews its lease (``locking.lease``, 30 seconds). After
a lost lock it acknowledges nothing and starts no further change; when the
lock was lost during a send, the result is ``unknown`` with
``duplicate_possible``. With an expiring lock store
such as Redis or a database, every single step between two confirmations must
stay below the lease: each transport involved needs a declared
``transports.overrides.<name>.operation_timeout``, and the time budgets of the
journal connection count as well. Otherwise the action is disabled with the
reason ``lease_not_safe``.

The locks only keep Insight operations apart. Native commands such as
``messenger:failed:retry``, your workers and external tools do not take part.

A Retry Step by Step
~~~~~~~~~~~~~~~~~~~~

#. The capability of the transport is checked, including the lock store, the
   lease and the sender guard.
#. The lock on the native id is acquired; the message is loaded again and
   compared.
#. The retry is prepared with the native redispatch: historical
   ``DelayStamp`` stamps are removed, the routing is
   checked, and no transaction may be open on the source or target
   connections.
#. The lock is confirmed, the ``pending`` audit entry is stored, the lock is
   confirmed again.
#. The message is sent. Before the first send, the sender guard checks the
   complete list of selected senders: the native Doctrine and Redis senders
   pass, AMQP only with publisher confirms, ``sync://`` and in-memory senders
   are refused, others pass only when declared in
   ``transports.retry_declared_async_transports``.
#. The original is acknowledged only after a confirmed send and with a valid
   lock.
#. The audit entry is completed, the events are dispatched, the lock is
   released.

The retried message carries a ``ManualRetryStamp``; only the attempt it
triggers gets the reserved tag ``retry:manual``.

Capabilities and Conservative Disabling
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

The transport registry is built from the native Messenger structures, and the
capabilities of a transport (list, find, count, retry, remove) come from the
interfaces of its actual receiver; an unknown structure disables a capability
instead of guessing from names. A count keeps the
native semantics of its transport, and an unknown count is never shown as 0.

A capability is ``supported``, ``unsupported``, ``not_applicable``,
``disabled`` or ``unavailable``. The bundle disables an action whenever a
safety condition cannot be met, for example without a usable lock store, with
an expiring store without operation budgets, on a bus without the sender
guard, or for a regular remove without an explicit opt-in. A role never enables a disabled capability.

Batches work on one transport, with at most 50 retries or 100 removes, a soft
time budget of 15 seconds and one audit entry; they stop after an ``unknown``
or ``partial`` result or a systemic failure.

The Worker Registry
-------------------

The internal ``WorkerMonitor`` observes the native worker events of every
``messenger:consume`` process and writes one entry per worker into the cache
pool ``workers.cache_pool``. It has no timer, no thread and no background
process: it writes at native events only, so a blocking handler, full
concurrency slots or a stop drain leave gaps in the heartbeat. The index of the registered workers changes only
under a lock, and readers see the state of the registry: ``ok``,
``incomplete``, ``index_missing`` or ``unavailable``. The registry never declares a worker dead; an entry
that is no longer written turns stale and expires. Its counters since the
start of a worker are operational figures, separate from the statistics of the
journal.

Statistics Snapshots
--------------------

Computing from the Journal
~~~~~~~~~~~~~~~~~~~~~~~~~~

``Statistics\StatisticsProvider`` computes key figures, series and groups
directly from ``messenger_execution``, with the same filter definition as the
execution list. There are no aggregate tables. The covering index ``idx_mi_execution_stats`` lets
these queries read a narrow index instead of the rows. Groups by root tag are limited to windows of at
most 24 hours.

Shared Snapshots
~~~~~~~~~~~~~~~~

``Statistics\StatisticsSnapshots`` keeps the results as snapshots in the pool
``cache.messenger_insight.snapshots``, shared by every process: the
dashboard, the statistics page, the blocks and the ``messenger:insight`` live
view. Key figures live 15 seconds, the throughput series 60 seconds and the
statistics 30 seconds. The keys are normalized and bound to the project
directory and the environment; a snapshot holds plain JSON data, never
payloads.

Coordinated Recomputation
~~~~~~~~~~~~~~~~~~~~~~~~~

Expensive statistics must not run once per open browser tab. The bundle
therefore coordinates the recomputation itself, through the Insight lock
store, so that it works across processes, hosts and on the command line:

* When a snapshot is expired or missing, exactly one process computes it: the
  one that gets a non-blocking lock for its key.
* The other processes get the last valid snapshot, marked as stale, with its
  original ``computed_at``. Without one, they wait up
  to half a second for the new snapshot and otherwise get ``unavailable``.
* Over all keys, at most four computations run at a time. Without a free
  slot, a request gets the stale snapshot or ``unavailable`` with the reason
  ``busy``.
* When the cache fails, only the lock holder computes and nothing is shared.
  When the lock store fails, nobody computes.

The last valid snapshot is kept for 20 times its lifetime, at least one hour.
A stale snapshot always shows when it was computed; an unavailable one says
so, and no figure is ever shown as 0 because it is missing.

The Scheduler Integration
-------------------------

The scheduler integration is optional. With ``scheduler.enabled: auto`` it is
active only when ``symfony/scheduler`` is installed and the native scheduler
is active with Messenger. It adds no scheduler engine
of its own and never changes your native scheduler configuration.

Runs
~~~~

Every observed native triggering of a task gets one run id (UUIDv7). All
messages of one triggering share it, because the native scheduler passes the
same message context to all of them; a native double triggering or a catch-up
stays a separate run. The integration adds a
``ScheduleRunStamp`` and a ``TraceStamp`` only in the positively identified
original step of a registered scheduler receiver; when the native scheduler
redispatches the message, the copy carries both, and the relay step itself
creates no execution. Executions of a run carry the
fields ``schedule_run_id``, ``schedule_name``, ``schedule_task_id``,
``schedule_triggered_at`` and ``schedule_manual`` and the reserved tags
``schedule``, ``schedule:<schedule>`` and ``schedule:<schedule>:<task>``,
plus ``manual`` for a manual trigger.
Retries keep the run; follow-up messages do not.

A task is identified by its schedule name and task id; an explicit
``ScheduleTaskIdStamp`` comes before the native id, and duplicate ids are
``ambiguous`` and refused for task actions. The run
history is read from the executions of the journal; there is no run table, so
its completeness is unknown.

Pauses
~~~~~~

A pause is a row in ``messenger_schedule_pause`` for a schedule or a task.
It acts through the native ``PreRunEvent``, and only in the original
scheduler step of a delivery: a message that was already sent, is running or
is retried is never canceled, and an unclear step cancels nothing. The pause state is read through a process-local
cache (``scheduler.pause.cache_ttl``, 5 seconds), so a change reaches other
processes with this delay. On a database failure the last known state
applies, otherwise ``scheduler.pause.initial_failure_strategy``; the scheduler
step has a circuit breaker of its own. Pausing an
active pause again keeps its start and counters; after its end, a new pause
starts fresh. A pause cannot stop everything: the
message factory of a task may already have run, and other ``PreRunEvent``
listeners and schedule callbacks are not necessarily suppressed. Suppressed runs are no executions; they are counted
on the pause.

Manual Triggers
~~~~~~~~~~~~~~~

``Scheduling\TaskTrigger`` dispatches the messages of a task once, in a fixed
order: capability and task check, lock, task
resolved again, durable audit entry, new run id, at most
``scheduler.trigger.max_messages`` (100) generated messages, routing checked
for all of them before the first send, asynchronous send with the lock
confirmed before every send, audit completion. When the limit is exceeded, a
provider fails or a route is refused, nothing is sent. A manual trigger adds
no ``ScheduledStamp``, dispatches no native scheduler event, changes no
checkpoint and does not simulate native callbacks.
"Triggered" means sent, not processed.

Retention and Pruning
---------------------

The journal keeps every execution and audit entry until
``messenger:insight:prune`` deletes it. There is no background job inside the
bundle; your cron job runs the command. ``Retention\JournalPruner`` works in
this order:

#. All options are validated.
#. The global prune lock is acquired; a second run is refused.
#. The lock store and the journal connection are checked.
#. A durable audit entry is stored (not for a dry run).
#. The protected scheduler runs are determined: the newest
   ``retention.keep_per_task`` runs of every task stay with all their
   executions.
#. Per outcome, the ids of the next batch (``prune.batch_size``, 5000) are
   read in keyset order and deleted in short ``DELETE`` statements of at most
   1000 ids, each in its own transaction and after a confirmation of the
   lock.
#. Before every further batch, the soft time budget (``prune.max_runtime``)
   is checked. The running batch is completed, then the run ends; the next run
   continues.
#. The audit entry is completed with the counts.

Executions are never changed, only deleted by id. Retention applies per
execution, not per message or trace, so the history of a message can have
gaps. The history of a removed scheduler task is deleted only on explicit
request, and only when its absence is proven. A dry
run counts with the same rules and changes nothing: no lock, no audit entry.
:doc:`Retention and Pruning </reference/retention>` describes the options.

The Doctor
----------

``messenger:insight:doctor`` checks the installation: platform and bundles,
journal, tracking, cache pools, lock store, transports, serializers, scheduler
and operation. It checks the availability of a package, the registration of
a bundle, the existence of a service and the actual configuration separately,
because one does not imply the other. Besides
reading, it runs only bounded probes: a temporary cache item, a temporary
lock and an encode and decode round trip of a probe message with the
serializer chain of each transport, in memory. It never dispatches, sends,
consumes or handles a message, calls no message factory, writes no execution
and changes no schema or configuration. It also
checks that message classes with a serialized type name are registered for
decoding.

Each check ends with ``PASS``, ``WARN``, ``FAIL`` or ``SKIP``. The doctor is an
installation diagnosis: it is no monitoring system and no security boundary,
and a warning never replaces a rule that the runtime enforces. A probe on one
host proves nothing about other hosts. The doctor stays available with the
kill switch.

The Kill Switch
---------------

``enabled: false`` switches the bundle off. It is a static switch of the
container configuration, not a runtime flag: environment placeholders are
refused, and a change needs a rebuilt container and restarted workers. Then nothing is tracked or written, no worker is
monitored, no scheduler pause is enforced, no header is exported or accepted,
the backend has no routes, and of the commands only the doctor remains.

Some parts stay on purpose:

* the Doctrine mapping and the DBAL types, so that the migration diffs of
  your application do not propose to drop the three tables;
* the stamp classes, so that messages already in your transports stay
  decodable;
* the privacy boundaries of the transports: strict ``none``, the defensive
  decoding of ``interop`` transports and the local stamps;
* the route import, which stays valid and yields no route.

Label and tag stamps that your code sets explicitly travel unchanged over
``native`` transports while the bundle is switched off; they are not redacted
then. The :doc:`kill switch recipe </cookbook/recipe_kill_switch>` shows the
partial switches and the removal of the bundle.

What the Bundle Does Not Do
---------------------------

Messenger Insight uses the framework and does not duplicate it:

* no worker, process manager or heartbeat process of its own;
* no scheduler engine, cron mechanism or background job of its own;
* no serializer of its own, and no replacement of your serializers: only
  transports with an ``interop`` or ``none`` policy are decorated;
* no IPC of its own: the report channel uses Symfony Cache;
* no patches to Symfony, and no change to the order of your middleware;
* no changes to the tables of a native inbox, outbox or transport, no migrations it runs itself, no cron job it
  installs, and no native identity stamps it enables;
* no attempt registry, no trace, delivery or run table and no statistics
  aggregates;
* no exactly-once guarantee.

:doc:`Out of Scope </reference/out_of_scope>` lists the features that are
deliberately not part of the bundle.
