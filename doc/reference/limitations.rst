Limitations and Operation
=========================

This chapter lists what the bundle supports, the limits it accepts by
design, its performance targets and the rules for running it in production.

Compatibility
-------------

+---------------------+------------------------------------------+------------------------------------+
| Component           | Supported                                | Notes                              |
+=====================+==========================================+====================================+
| PHP                 | 8.4.1 or higher                          | tested on 8.4 and 8.5              |
+---------------------+------------------------------------------+------------------------------------+
| Symfony             | 8.2 or higher, ``symfony/messenger``     | Messenger, Lock, Cache and         |
|                     | 8.2.1 or higher                          | Console; Scheduler optional        |
+---------------------+------------------------------------------+------------------------------------+
| Doctrine            | DBAL 4.3, ORM 3.8 and DoctrineBundle 3.1 | no DBAL 3                          |
|                     | or higher                                |                                    |
+---------------------+------------------------------------------+------------------------------------+
| Journal database    | MySQL 8.4 LTS, MariaDB 10.11 or higher,  | SQLite for tests only; no          |
|                     | each with ``pdo_mysql`` or ``mysqli``    | PostgreSQL                         |
+---------------------+------------------------------------------+------------------------------------+
| Backend             | optional:                                | TwigBundle, SecurityBundle,        |
|                     | ``vivace-project/admin-orm-bundle`` 1    | KnpMenuBundle                      |
|                     | and                                      |                                    |
|                     | ``vivace-project/adminlte-theme-bundle`` |                                    |
|                     | 1, StimulusBundle                        |                                    |
+---------------------+------------------------------------------+------------------------------------+
| Transports          | Doctrine, Redis, AMQP, in-memory and     | AMQP as retry target only with     |
|                     | sync                                     | publisher confirms; no             |
|                     |                                          | administrative actions on          |
|                     |                                          | in-memory and sync; other senders  |
|                     |                                          | only when your application         |
|                     |                                          | declares them                      |
+---------------------+------------------------------------------+------------------------------------+
| Exports             | ``vivace-project/exporter`` 1, with the  | XLSX only with                     |
|                     | backend                                  | ``openspout/openspout`` 5 and      |
|                     |                                          | ``ext-zip``; otherwise CSV and     |
|                     |                                          | JSON                               |
+---------------------+------------------------------------------+------------------------------------+

Known Limits
------------

The bundle observes your message processing; it does not control it. These
limits follow from that, and from its rule never to block your handlers.

Recording
    No complete record after an out-of-memory error, ``SIGKILL`` or a crash of
    the host, and no record of an attempt that started but never ended. A
    redelivery by the broker can repeat an attempt number. When a native
    retry or failure sender throws an exception, the execution can be
    missing. A missing handler, a decoding failure or a failing middleware
    before the first handler creates no execution.

Outcome and transactions
    ``handled`` means that the Messenger processing was observed as
    successful, not that every side effect was stored durably. ``retrying``
    and ``failed`` do not guarantee that the forwarding succeeded.
    Transactions that handlers open themselves, or that are open outside the
    bus, limit what can be observed.

Times
    ``queued_at`` is the observed time of the send, not a time the broker
    confirmed. Contradictory times stay empty.

Journal
    An outage of the journal can lose data. The time budgets limit the
    blocking per operation, not the total duration of a write. If your code
    uses the journal connection for something else, the bundle cannot detect
    it.

Workers
    The bundle cannot reliably tell a busy worker from a dead one, keeps no
    history of workers and measures no CPU. Native heartbeats pause while a
    handler blocks, while all slots are busy and while a worker drains before
    it stops. The registry state ``ok`` does not guarantee that every running
    worker is listed.

Transports and actions
    An unavailable cache or transport is never shown as empty. The count of a
    transport follows its native meaning and is not a uniform queue length.
    Retry and remove are no distributed transaction, and there is no global
    lock against other consumers or native commands. A lock lost during a
    send gives ``unknown`` with ``duplicate_possible``.

Scheduler
    Double triggerings by the native scheduler stay separate runs. A pause
    suppresses only the observed original scheduler step and reaches other
    processes only after their pause cache expires. A stateful schedule may
    catch up runs after an outage during a pause. Scheduler transports with a
    DSN resolved at runtime are not recognized.

Flows and runs
    Flows can be incomplete because of missing data, retention or untracked
    messages. The run history is observed; its completeness is unknown.

Interop
    ``none`` starts a new trace and attempt at every crossing. Headers from
    outside are not authenticated. The bundle protects only its own stamps.

Backend and statistics
    The keyset lists are no consistent snapshot. JSON object keys have no
    guaranteed order. Statistics snapshots can be out of date. A period alone
    guarantees no response time. Root-tag groups are limited to 24 hours and
    expensive filters to 7 days.

Exports
    An export is no consistent snapshot across its batches. ``success`` means
    that the file was produced, not that it was received.

Retention
    The retention applies per execution, so the history of a message can have
    gaps. Deleted data cannot be restored. The bundle cannot verify your cron
    job.

Privacy and audit
    There is no automatic anonymization. The capture limits bound the
    traversal of the data, but not your code that runs during it
    (``JsonSerializable``, ``Stringable``, resolvers, the redactor). The audit
    does not cover everything: native commands such as
    ``messenger:failed:retry`` write no audit entry of the bundle. The audit is
    no tamper-proof compliance archive.

Kill switch
    The switch is static: changing it needs a container rebuild and a restart
    of the workers.

Events
    The events of the bundle have no guaranteed delivery.

Parallel Workers
----------------

The bundle supports two execution models: worker processes, one or many,
each started with ``messenger:consume``, and the native process concurrency
of ``messenger:consume --concurrency``, in which executor processes run the
handlers and report their results to the receiving worker through the report
channel (see :doc:`Tracking </reference/tracking>`). Threads of
``ext-parallel``, other execution strategies and overlapping fibres of your
own are not confirmed.

With native process concurrency, the report pool
(``tracking.report_cache_pool``) must be shared by the receiving worker and
its executors; the default filesystem pool works on one host. When the pool
fails, successful executions without a report are not recorded, and damaged
or oversized reports are refused. ``messenger:insight:doctor`` checks the pool
(``cache.reports``).

Performance
-----------

Tracking writes every execution synchronously and durably into the journal.
The performance targets apply to MySQL 8.4 and MariaDB 10.11 with full
durability (``innodb_flush_log_at_trx_commit = 1``, the InnoDB doublewrite
buffer on and, with a binary log, ``sync_binlog = 1``) on a documented
reference environment; they are targets, not guarantees for any hardware.

Tracking:

* with tracking switched off, the bundle adds less than 0.1 ms per message;
* with the default tracking, the 95th percentile of the additional time per
  execution is below 5 ms;
* capturing payloads and handler results, and the report channel of parallel
  workers, are measured separately.

Measured with tracking switched off, the bundle added at most 0.041 ms (95th
percentile): the target is met. Measured with the default tracking:

=============  ==========  ==================  ==================
Server         Binary log  Additional, median  Additional, P95
=============  ==========  ==================  ==================
MariaDB 10.11  off         2.0 ms              3.5 ms
MySQL 8.4      off         2.5 ms              5.9 ms
MySQL 8.4      on          4.7 ms              7.8 ms
MariaDB 10.11  on          4.0 ms              9.0 ms
=============  ==========  ==================  ==================

The target for the default tracking is met only on MariaDB without a binary
log. The additional time is essentially one durable INSERT per execution, and
a binary log with ``sync_binlog = 1`` roughly doubles its cost. Faster
variants, such as bundled or asynchronous journal writes, would give up the
rule that every execution is stored durably at once; they are out of scope
(:ref:`V2+-27 <v2-27>`). See also
:doc:`Journal Performance on MySQL and MariaDB </cookbook/recipe_database_performance>`.

The reference measurement ran on a notebook with Apple Silicon, with the
database servers in Docker containers of an OrbStack virtual machine (10
vCPU, about 21 GB RAM): MySQL 8.4.13 and MariaDB 10.11.20 with an InnoDB
buffer pool of 4 GiB and full durability, PHP 8.4 with OPcache. Each value is
the median of three interleaved runs of 2000 messages after 200 warm-up
messages, each with a complete journal. Other hardware gives other values.

The backend, with 10 million executions in the journal (95th percentile,
measured on both servers in the reference environment described above):

=====================================  =============  ==================
Function                               Target         Measured
=====================================  =============  ==================
The default list of executions         below 1 s      about 10 ms
The detail of an execution             below 500 ms   4 to 10 ms
A list filtered by trace               below 1 s      about 5 ms
Dashboard key figures, not cached      below 2 s      0.5 to 1.1 s
Dashboard key figures, cached          below 200 ms   1 to 12 ms
Statistics, cached                     below 200 ms   about 16 ms
Statistics of the last 24 hours        below 2 s      3.0 to 3.6 s
Root-tag groups of the last 24 hours   below 2 s      6.0 to 7.6 s
Statistics of long periods             below 5 s      10.6 to 17.4 s
=====================================  =============  ==================

The lists, the details and the key figures meet their targets, also while
up to eight workers write to the journal at the same time. The statistics
without a cache do not: their cost grows with the number of executions in
the chosen period, not with the size of the journal. In this measurement, 10
million executions with the default retention meant about 720,000
executions per day and 4.5 million in 7 days; the statistics of 24 hours
read about 4 to 5 microseconds per execution. From this cost, 100,000
executions per day would give roughly half a second for 24 hours (an
estimate, not a measurement).

The snapshot cache serves repeated requests for the same period and filter
within its lifetime in about 16 ms, and the bundle computes each snapshot only
once for all users (see :doc:`Architecture </reference/architecture>`). The
cache does not remove the cost: every recomputation after the lifetime runs
the slow queries again.
A single query stops at the read budget of the journal connection
(``journal.timeouts.read``, 5 seconds by default): on very large periods a
part of the statistics page can then be shown as not available. The
expensive filters (label, tag, worker and error without a match) read the
whole chosen period; at 4.5 million executions in 7 days they reach the read
budget.

Writing stays fast under this load: with 1, 4 and 8 workers at 25 inserts per
second each, and 4 workers at 50 per second (up to 200 inserts per second in
total, the tested range), no insert was lost and the 95th percentile of an
insert was at most 22 ms. The statistics index costs no
measurable time on the insert.

Pruning works in short statements of at most 1000 ids, each in its own
transaction, so that concurrent journal inserts do not wait for it: the
default retention removed about 720,000 executions in 28 to 47 seconds, a
manual prune 5.5 million in 3 to 6 minutes, without lock waits. On MySQL, the
first selection of a manual prune over all outcomes can reach the read budget
when the buffer pool is cold; the run then stops without deleting anything,
and a repeated run completes. Exports at their limits (100,000 rows as CSV or
JSON, 25,000 as XLSX) took 1.4 to 2.5 seconds, with constant memory.

Operation
---------

* Run ``messenger:insight:prune --no-interaction`` daily from cron (see
  :doc:`Retention and Pruning </reference/retention>`).
* Run ``messenger:insight:doctor`` after every deployment, with ``--strict``
  in CI once every warning is resolved (see
  :doc:`Console Commands </reference/console>`).
* On several hosts, share the cache pools of the report channel, the worker
  registry and the statistics snapshots, and the lock store. With an expiring
  lock store, declare ``operation_timeout`` for every transport (see
  :doc:`Configuration </reference/configuration>`).
* Keep producers of different trust on separate transports, and accept
  interop headers only from producers you trust (see
  :doc:`Security and Privacy </reference/security>`).
* Restart the workers after every change of the configuration and every
  deployment: a worker keeps the container it started with.
* On large journals, create indexes with online DDL, and start pruning with
  ``--dry-run`` and a short ``--max-runtime``.
