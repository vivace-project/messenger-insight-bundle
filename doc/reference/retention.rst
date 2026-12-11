Retention and Pruning
=====================

The journal keeps every execution and every audit entry until
``messenger:insight:prune`` deletes it. The bundle has no background job, no
archive or aggregation table and no automatic partitioning: run the command
daily from a cron job of your server, for example:

.. code-block:: text

    15 3 * * * cd /srv/app && php bin/console messenger:insight:prune --no-interaction

Retention
---------

Without options, the command deletes what is older than the configured
retention:

+--------------------------------------------------------+----------+------------------------------+
| Data                                                   | Default  | Option                       |
+========================================================+==========+==============================+
| ``handled`` executions                                 | 14 days  | ``retention.handled``        |
+--------------------------------------------------------+----------+------------------------------+
| ``retrying`` executions                                | 30 days  | ``retention.retrying``       |
+--------------------------------------------------------+----------+------------------------------+
| ``failed`` executions                                  | 90 days  | ``retention.failed``         |
+--------------------------------------------------------+----------+------------------------------+
| ``skipped`` executions (inbox duplicates, paused runs) | 7 days   | ``retention.skipped``        |
+--------------------------------------------------------+----------+------------------------------+
| audit entries                                          | 365 days | ``retention.audit``          |
+--------------------------------------------------------+----------+------------------------------+
| newest runs kept per scheduler task                    | 10       | ``retention.keep_per_task``  |
+--------------------------------------------------------+----------+------------------------------+
| minimum age of the last run of an orphaned task        | 30 days  | ``retention.orphan_min_age`` |
+--------------------------------------------------------+----------+------------------------------+

.. code-block:: yaml

    # config/packages/vivace_messenger_insight.yaml
    vivace_messenger_insight:
        retention:
            handled: 7d
            retrying: 30d
            failed: 3m
            skipped: 2d
            audit: 1m
            keep_per_task: 20
            orphan_min_age: 30d

Durations are written as ``15s``, ``5min``, ``2h``, ``14d``, ``2w`` or ``3m``
(a month is 30 days; minutes are ``min``, never ``m``). Every retention is at
least one hour, the orphan minimum age at least one day.

The retention applies **per execution**, not per message or trace: an
earlier ``retrying`` attempt can outlive a later ``handled`` one, so the
history of a message may have gaps. Deleted data cannot be restored. The audit
retention is independent of the executions; a running prune never deletes
its own audit entry.

The Prune Command
-----------------

.. code-block:: terminal

    # the configured retention, e.g. from cron
    $ php bin/console messenger:insight:prune

    # what the rules would delete now
    $ php bin/console messenger:insight:prune --dry-run

    # handled executions older than 7 days, except scheduled ones
    $ php bin/console messenger:insight:prune --outcome=handled --older-than=7d --exclude-schedules

    # only audit entries older than 400 days
    $ php bin/console messenger:insight:prune --audit-only --older-than=400d

    # separate mode: orphaned task pauses
    $ php bin/console messenger:insight:prune --orphan-pauses --dry-run

The command supports these options:

``--older-than=DURATION``
    The age limit of the selected executions, or of the audit entries with
    ``--audit-only``; at least ``1h``.
``--outcome=VALUE``
    ``handled``, ``retrying``, ``failed`` or ``skipped``; repeatable.
``--class=FQCN``
    An exact message class; repeatable.
``--transport=NAME``
    A transport, ``-`` for executions without a transport (synchronous ones);
    repeatable.
``--tag=TAG``
    A tag that must match, hierarchically (``billing`` matches
    ``billing:invoice``); repeatable, and every tag must match.
``--not-tag=TAG``
    A tag that must not match; repeatable.
``--exclude-schedules``
    Leaves out scheduled executions (those with scheduler fields or the
    reserved tag ``schedule``).
``--keep-per-task=N``
    The newest runs kept per scheduler task, 1 to 1000. Default:
    ``retention.keep_per_task``.
``--ignore-keep-per-task``
    Deletes the protected runs as well.
``--orphans``
    Only the history of orphaned tasks (see below).
``--execution-mode=sync|async``
    The mode of the executions.
``--application-version=VERSION``
    A deployment version; repeatable.
``--batch-size=N``
    The rows per batch. Default: ``prune.batch_size`` (5000), at most
    ``prune.max_batch_size`` (20000). Each batch is deleted in statements of
    at most 1000 ids.
``--max-runtime=SECONDS``
    The soft time budget. Default: ``prune.max_runtime`` (120), at most 3600.
``--audit-only``, ``--execution-only``
    Only audit entries, or only executions; they exclude each other.
``--dry-run``
    Only counts: no change, no lock, no audit entry.
``--orphan-pauses``
    The separate mode for orphaned task pauses; combinable only with
    ``--dry-run``.
``--actor``, ``--reason``
    The actor (default ``cli:<user>``) and the reason recorded in the audit
    entry.
``--format=text|json``
    The output format.

Several values of one option are combined with OR, different options with
AND. Without options, the configured outcome and audit retention apply. An
execution option or ``--older-than`` restricts the run to executions: an
execution filter never deletes audit entries implicitly. Invalid values and
contradicting options are refused before anything is read or deleted (exit
code 2). The period limits of the backend filters do not apply to pruning.

A run beyond the configured retention (with an execution filter,
``--older-than``, ``--keep-per-task``, ``--ignore-keep-per-task``,
``--orphans`` or ``--orphan-pauses``) asks for a confirmation in an
interactive terminal. With ``--no-interaction``, or without a terminal as in
cron, it runs as requested.

The exit code is ``0`` on success, also when the time budget ended the run,
``1`` for a failed or partial run or a declined confirmation, and ``2`` for
invalid input.

The Order of a Run
------------------

#. All options are validated.
#. The command takes the global prune lock without waiting; a second run at
   the same time is refused with ``prune_running``.
#. It checks the lock and the database: with an expiring lock store, the
   time budget of one journal step must be below ``locking.lease``, and no
   transaction may be open on the journal connection.
#. It writes one durable audit entry ``journal_prune`` before anything is
   deleted (not for a dry run). Without it, nothing is deleted.
#. It determines the protected scheduler runs and, with ``--orphans``, the
   orphaned tasks. The lock is confirmed between the tasks; the time budget
   does not end this phase.
#. For each outcome, it selects the ids of the next batch in the order of
   ``finished_at`` and ``id``, without the protected runs.
#. It deletes each batch in short ``DELETE ... WHERE id IN (...)`` statements of
   at most 1000 ids, each in its own transaction and only after a
   confirmation of the lock. Executions are deleted by id and never changed.
#. Before every further batch, it checks the time budget.
#. It reports the result and completes the audit entry with the counts, the
   duration, the batches and the reason.
#. It releases the lock.

The soft time budget lets the running batch finish and then stops: the run is
**successful but incomplete** (exit code 0, ``complete: no``). The next run
continues with the remaining data; there is no persistent cursor.

A lost lock stops the run before the next ``DELETE``. A ``DELETE`` whose
outcome is unknown, for example because the connection was lost, is never
repeated. The result names only the confirmed deletions, with the status
``partial``, ``failed`` or ``unknown`` and exit code 1.

Keep-Per-Task
-------------

The newest observed runs of every scheduler task (schedule name and task id)
are kept with **all** their executions: also when they have different
outcomes, several traces or transports, later retries, or when the filters
of a run match only part of it. Runs are ordered by their trigger time
(``schedule_triggered_at``, not the last retry), equal trigger times by the
run id; scheduled and manual runs count together.

The protection is computed from the whole journal, not from the filtered
rows. Executions without a run id form no run. When the protection cannot be
determined, because of a database error or more than 100,000 protected runs,
nothing is deleted. Only ``--ignore-keep-per-task`` lifts the protection.

Orphans
-------

``--orphans`` selects the history of tasks that are proven to be gone. A task counts as orphaned when:

* its schedule is registered and resolves with at least one task;
* every task of the schedule has a static message provider and an
  unambiguous id;
* the task is missing from the schedule;
* its last observed run is older than ``retention.orphan_min_age``.

A failing provider, an unregistered schedule, a disabled scheduler
integration, dynamic message providers or ambiguous ids are no proof, also
not after the minimum age. Message factories are never called. The newest
runs of an orphaned task stay protected unless you add
``--ignore-keep-per-task``.

Orphaned **task pauses** are removed only in the separate mode
``--orphan-pauses``: pauses of tasks that are missing from a registered,
resolved, static schedule and that showed no activity (start, last skip) for
the minimum age. The mode writes one audit entry ``orphan_pause_cleanup`` and
removes each pause under its own lock; under the lock, the task must still be
missing and the pause unchanged, otherwise it is kept. One call removes at
most 1000 pauses; a partial result names the rest.

The Dry Run
-----------

``--dry-run`` applies the same validation, filters, protection and orphan
rules, counts what would be deleted now and changes nothing: no ``DELETE``,
``INSERT`` or ``UPDATE``, no lock and no audit entry. A later real run may
delete a different set, because new executions arrived or runs lost their
protection. On large journals, the dry run respects the time budget as well.

Pruning From Your Code
----------------------

``Vivace\MessengerInsightBundle\Retention\JournalPruner::prune()`` follows the
same rules; see :doc:`Developer API </reference/public_api>`. After a real
run, the bundle dispatches ``JournalPrunedEvent`` and
``AdministrativeActionCompletedEvent``.

Operation
---------

* Run the command daily with ``--no-interaction``. A run ended by the time
  budget is no error.
* Pruning frees space inside the table but does not shrink the database file;
  whether to run ``OPTIMIZE TABLE`` is a decision of your database
  operation.
* On a large existing journal, start with ``--dry-run`` and a short
  ``--max-runtime``.
* The audit retention runs after the executions. When every run ends on the
  time budget, the audit is pruned only after the backlog of executions is
  gone; run ``--audit-only`` separately if needed.
* The bundle cannot verify that your cron job runs; ``messenger:insight:doctor``
  says so as well.

With 10 million executions, the default retention removed about 720,000
executions in 28 to 47 seconds, within the default time budget, and a manual
prune removed 5.5 million in 3 to 6 minutes. Concurrent workers lost no
insert and waited for no lock; the 95th percentile of their inserts was
26 to 35 ms. The short statements of at most 1000 ids, each in its own
transaction, serve this purpose. See
:doc:`Limitations and Operation </reference/limitations>`.
