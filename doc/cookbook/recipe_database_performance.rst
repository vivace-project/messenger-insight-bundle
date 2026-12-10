Journal Performance on MySQL and MariaDB
========================================

Messenger Insight writes its journal synchronously: when a worker has
handled a message, it stores the execution before it continues. The cost of
tracking is therefore mostly the cost of your database server for one
durable write. This recipe explains what the journal asks of MySQL and
MariaDB, why you should keep full durability, what the binary log costs, and
how the indexes and the pruning behave.

What Tracking Costs
-------------------

Tracking writes **one INSERT per execution** into ``messenger_execution``,
whatever the number of handlers. The INSERT runs in auto-commit mode on the
journal connection, after the outcome is known. Nothing else of the tracking
touches the database: the dispatch and the send only add stamps, and the
worker registry and the statistics snapshots live in cache pools.

Every INSERT is one durable commit. On a server with full durability, a
commit waits until the redo log, and with the binary log also the binary log,
are flushed to disk. This wait, not the work of the bundle in PHP, is the
main part of the tracking overhead.

The size of a row matters less, but it grows with what you capture:

* payloads (at most 64 KiB) and handler results (at most 16 KiB each) only
  when you enable their capture;
* error messages, error details and stack frames only for failures;
* labels and tags always, within their limits.

The rest of the bundle writes rarely: an audit entry per administrative
action, a counter update when a scheduler pause suppresses a run, and the
deletions of the prune command.

The target for the tracking overhead is an additional 95th percentile of less
than 5 milliseconds per execution, measured with full durability and a
complete journal. The reference measurement gave:

=============  ==========  ==================  ==================
Server         Binary log  Additional, median  Additional, P95
=============  ==========  ==================  ==================
MariaDB 10.11  off         2.0 ms              3.5 ms
MySQL 8.4      off         2.5 ms              5.9 ms
MySQL 8.4      on          4.7 ms              7.8 ms
MariaDB 10.11  on          4.0 ms              9.0 ms
=============  ==========  ==================  ==================

The reference measurement ran on a notebook with Apple Silicon, with the
database servers in Docker containers of an OrbStack virtual machine (10
vCPU, about 21 GB RAM): MySQL 8.4.13 and MariaDB 10.11.20 with an InnoDB
buffer pool of 4 GiB and full durability, PHP 8.4 with OPcache. Each value is
the median of three interleaved runs of 2000 messages after 200 warm-up
messages, each with a complete journal. Other hardware gives other values.

The target is met only on MariaDB without a binary log; the next section
explains why.

Keep Full Durability
--------------------

Run the database of the journal with full durability:

.. code-block:: ini

    # my.cnf
    [mysqld]
    innodb_flush_log_at_trx_commit = 1
    innodb_doublewrite = ON
    # only relevant when the binary log is on
    sync_binlog = 1

``innodb_flush_log_at_trx_commit = 1`` flushes the redo log at every commit,
the doublewrite buffer protects the data pages against torn writes, and
``sync_binlog = 1`` flushes the binary log at every commit. MySQL 8.4 uses
these values by default. MariaDB 10.11 flushes the redo log and uses the
doublewrite buffer by default as well, but does not flush the binary log at
every commit: set ``sync_binlog = 1`` yourself when you enable it.

Lower settings, such as ``innodb_flush_log_at_trx_commit = 2``, make every
commit cheaper by risking the last commits on a crash. The journal usually
lives on the same server as your business data, so this risk would not stay
with the journal. Do not lower the durability of your server to make tracking
cheaper. The bundle never changes server settings and does not depend on
them; its own measurements use full durability.

The Binary Log
--------------

MySQL 8.4 enables the binary log by default; MariaDB 10.11 does not. With the
binary log and ``sync_binlog = 1``, every commit writes and flushes the
binary log in addition to the redo log. This roughly doubles the cost of a
durable INSERT, and with it the cost of tracking, on both servers. Configured
the same way, MySQL and MariaDB behave alike: a difference between them is
usually a difference in the binary log.

In the reference measurement, a single durable journal INSERT took 2.0 ms
on MySQL and 1.8 ms on MariaDB without the binary log, and 4.6 ms and 3.6 ms
with it (medians).

Whether you need the binary log is a decision of your database operation,
not of this bundle: replication and point-in-time recovery depend on it. Keep
it when you rely on them, and take its cost into account when you size the
server.

The Indexes
-----------

``messenger_execution`` has a primary key, a unique key on ``execution_id``
and these indexes:

==================================  =========================================
Index                               Columns
==================================  =========================================
``idx_mi_execution_finished``       ``finished_at``, ``id``
``idx_mi_execution_trace``          ``trace_id``, ``attempt``
``idx_mi_execution_correlation``    ``correlation_id``
``idx_mi_execution_message``        ``message_id``
``idx_mi_execution_outcome``        ``outcome``, ``finished_at``
``idx_mi_execution_class``          ``message_class``, ``finished_at``
``idx_mi_execution_transport``      ``transport``, ``finished_at``
``idx_mi_execution_run``            ``schedule_run_id``
``idx_mi_execution_keep``           ``schedule_name``, ``schedule_task_id``,
                                    ``schedule_triggered_at``
``idx_mi_execution_stats``          ``finished_at``, ``outcome``,
                                    ``message_class``, ``transport``,
                                    ``execution_mode``,
                                    ``application_version``, ``wait_ms``,
                                    ``queue_latency_ms``, ``run_ms``,
                                    ``memory_peak``
==================================  =========================================

They serve the execution list and its filters, the trace, flow and run
details, and the retention. Every index costs time on every INSERT and every
DELETE, so the bundle defines no index without a query that needs it.

The **statistics index** ``idx_mi_execution_stats`` is the widest. It covers
every column that the key figures, the throughput series and the groups by
class, transport, mode and deployment read, so these queries scan the narrow
index instead of the rows with their JSON and text columns. It makes the INSERT and the pruning a little more
expensive, and the statistics over longer periods much cheaper. With 10
million executions it takes about 1.2 to 1.3 GiB on disk; on the insert, the
reference measurement showed no measurable difference with and without it.

Keep all of these indexes. The doctor checks that every index of the mapping
exists (``journal.indexes``); without them, the queries of the backend and
of the retention become slow on a large journal. Add indexes of your own
only when you have measured a query that needs them.

When you add an index to a large existing journal, use online DDL, so that
the workers keep writing while the index is built:

.. code-block:: sql

    ALTER TABLE messenger_execution
        ADD INDEX idx_mi_execution_stats (finished_at, outcome, message_class,
            transport, execution_mode, application_version, wait_ms,
            queue_latency_ms, run_ms, memory_peak),
        ALGORITHM=INPLACE, LOCK=NONE;

Reading the Journal
-------------------

The backend is built to read a large journal without long scans:

* The execution list pages with a keyset on ``finished_at`` and ``id``,
  without ``COUNT`` and ``OFFSET``.
* Filters that search in texts (the label, a tag path, a worker prefix, the
  error text) and the exact worker id need a period of at most seven days.
* Groups by root tag need a period of at most 24 hours.
* Statistics are shared snapshots: one process computes a snapshot while the
  others reuse the last one, and at most four computations run at a time.

These limits are part of the filters of the backend, the statistics, the
exports and the public read services alike.

Pruning and the Size of the Journal
-----------------------------------

``messenger:insight:prune`` deletes in batches (``prune.batch_size``, 5000
rows by default), and each batch in ``DELETE`` statements of at most 1000
ids, each in its own short transaction, so every statement holds its locks
only briefly. An INSERT of a worker waits at most
``journal.timeouts.lock_wait`` (2 seconds) for a lock; after one repetition,
a write that still waits is dropped like any other failed journal write.
With 10 million executions, the default retention removed about 720,000 rows
in 28 to 47 seconds and a manual prune 5.5 million in 3 to 6 minutes; the
single DELETE statements took 70 to 140 ms at the 95th percentile, and no
worker waited for a lock.

Pruning frees space inside the table, which new rows reuse, but it does not
shrink the files of the table. Rebuilding the table, for example with
``OPTIMIZE TABLE``, is a decision of your database operation; the bundle
never does it.

The size of the journal follows from your throughput and your retention. If
the journal grows too large, shorten the retention of the outcome that
dominates, usually ``retention.handled``. On a large existing journal, start
the prune command with ``--dry-run`` and a short ``--max-runtime``; every run
continues where the last one stopped.

See :doc:`Retention and Pruning </reference/retention>` for the options and
:doc:`Limitations and Operation </reference/limitations>` for the measured
behavior of the bundle.
