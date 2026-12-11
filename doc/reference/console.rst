Console Commands
================

VivaceMessengerInsightBundle provides the following console commands:

* ``messenger:insight`` shows a live view of workers, transports and journal
  key figures;
* ``messenger:insight:doctor`` checks the installation and the configuration
  without side effects;
* ``messenger:insight:prune`` enforces the retention and prunes selected
  executions;
* ``messenger:insight:schedule:list`` lists schedules, tasks, pauses and the
  next regular dates;
* ``messenger:insight:schedule:pause``, ``messenger:insight:schedule:resume``
  and ``messenger:insight:schedule:trigger`` pause and resume schedules and
  tasks and trigger a task by hand.

The four scheduler commands exist only while the scheduler integration is
active (see :doc:`Scheduler Integration </reference/scheduler>`). With the
kill switch (``enabled: false``), only the doctor remains. The output of all
commands is English, and the native options such as ``--no-interaction``,
``--quiet`` and ``--verbose`` apply.

Common Rules
------------

All commands use the same exit codes:

=====  ======================================================================
Code   Meaning
=====  ======================================================================
``0``  Success, also for a prune run that its time budget ended
``1``  A failed execution, a partial result or a declined confirmation
``2``  Invalid input or configuration: an unknown option, a missing value,
       an invalid value, an unknown schedule or task
=====  ======================================================================

Durations are written as ``15s``, ``5min``, ``2h``, ``14d``, ``2w`` or ``3m``
(a month is 30 days).

The administrative commands pause, resume, trigger and prune accept
``--reason`` and ``--actor`` for their audit entry; the actor defaults to
``cli:<user>`` with the name of the operating system user. Pause, resume,
trigger and a prune beyond the configured retention ask for a confirmation in
an interactive terminal and run as requested with ``--no-interaction``. The
output of the scheduler commands shows the result of the change and the
status of its audit entry separately; an audit entry that could not be
completed stays ``pending``. For example:

.. code-block:: text

    pause: success (paused)
    audit: success (0193f1c2-...)

Native commands such as ``messenger:failed:retry`` or
``messenger:failed:remove`` keep their native behavior and write no audit
entry of the bundle.

messenger:insight
-----------------

The ``messenger:insight`` command shows the workers, the transports with
their counts and the key figures of the journal in the terminal, and redraws
them every second until you press ``q`` or ``Ctrl+C``:

.. code-block:: terminal

    $ php bin/console messenger:insight

    # one view, with the key figures of the last hour
    $ php bin/console messenger:insight --once --period=1h

    # only these transports
    $ php bin/console messenger:insight --transport=async --transport=failed

It supports three options:

``--once``
    Prints one view and ends. Without an interactive terminal (cron, a pipe,
    CI), the command always prints one view.

``--period``
    The period of the journal figures: ``1h``, ``24h`` (default), ``today``,
    ``yesterday``, ``7d``, ``last-week``, ``30d``, ``last-month``, ``90d`` or
    ``all``.

``--transport``
    Limits the transports and the journal figures to this transport;
    repeatable. An unknown name is refused (exit code 2).

The journal figures come from the same shared statistics snapshots as the
backend and are read again when their snapshot expires (every 15 seconds).
The workers and the transport counts are read again every five seconds; the
counts themselves are cached for ``transports.count_cache_ttl`` seconds. A
redraw alone queries neither the database nor a broker, also not when the
snapshot cache fails.

States are shown as such, never as 0: a snapshot that is out of date with
its computation time, ``unavailable``, ``not supported`` or
``not applicable``. The live worker figures and the historical figures of the
journal are shown separately. The view contains no payload and no message
content beyond class names. Without the PHP extension ``pcntl``, the command
leaves the terminal mode unchanged: end it with ``Ctrl+C``, or ``q`` followed
by ``Enter``.

messenger:insight:doctor
------------------------

The ``messenger:insight:doctor`` command checks the installation and the
configuration of the bundle. Run it after every deployment:

.. code-block:: terminal

    $ php bin/console messenger:insight:doctor

    # machine-readable
    $ php bin/console messenger:insight:doctor --format=json

    # warnings fail as well; -v shows the details of every check
    $ php bin/console messenger:insight:doctor --strict -v

Every check ends with one of four results:

``PASS``
    Verified.
``WARN``
    Works with a limit, or could only partly be verified.
``FAIL``
    Not usable as configured.
``SKIP``
    An optional integration is not installed or not active.

The exit code is ``1`` when a check fails, with ``--strict`` also when a check
warns, and ``2`` for invalid options. In CI, use ``--strict`` once every
warning is resolved. With ``--format=json``, the command prints an object
with ``status`` (``ok`` or ``failed``), ``strict``, ``counts`` per result,
the ``checks`` (each with ``area``, ``id``, ``status``, ``message`` and
``details``) and the ``notes``. The ids of the checks are stable.

The Checks
~~~~~~~~~~

+----------------------------------+----------------------------------------------------------------------------+
| Check                            | What it verifies; what a FAIL or WARN means                                |
+==================================+============================================================================+
| ``platform.php``,                | The PHP and Symfony versions. FAIL: older than required.                   |
| ``platform.symfony``             |                                                                            |
+----------------------------------+----------------------------------------------------------------------------+
| ``platform.packages``            | The required packages, with their versions. FAIL: a package is missing.    |
|                                  | The packages of the backend are optional.                                  |
+----------------------------------+----------------------------------------------------------------------------+
| ``platform.extensions``          | The PHP extensions ``json``, ``mbstring`` and ``ctype``. FAIL: one is      |
|                                  | missing.                                                                   |
+----------------------------------+----------------------------------------------------------------------------+
| ``platform.optional_extensions`` | ``amqp`` and ``redis`` for the configured transports, ``pcntl`` for the    |
|                                  | live view. WARN: one is missing.                                           |
+----------------------------------+----------------------------------------------------------------------------+
| ``platform.bundle``              | The bundle is registered in the kernel. FAIL: it is not.                   |
+----------------------------------+----------------------------------------------------------------------------+
| ``platform.backend``             | The bundles of the backend: VivaceAdminBundle, VivaceBlockBundle,          |
|                                  | VivaceAdminORMBundle, the theme bundle, StimulusBundle, TwigBundle and     |
|                                  | SecurityBundle. FAIL: one is missing (without StimulusBundle, the layout   |
|                                  | of the admin fails). SKIP: the backend is disabled or not installed.       |
+----------------------------------+----------------------------------------------------------------------------+
| ``journal.connection``           | The journal database is reachable. FAIL: it is not.                        |
+----------------------------------+----------------------------------------------------------------------------+
| ``journal.separate``             | The journal uses its own connection. FAIL: it uses the business            |
|                                  | connection, so journal writes would join business transactions.            |
+----------------------------------+----------------------------------------------------------------------------+
| ``journal.tables``               | The three tables exist. FAIL: generate and run the migration.              |
+----------------------------------+----------------------------------------------------------------------------+
| ``journal.mapping``              | The Doctrine mapping of the three tables is loaded. FAIL: it is            |
|                                  | incomplete. WARN: the entity manager is not available, so mapping and      |
|                                  | schema were not compared.                                                  |
+----------------------------------+----------------------------------------------------------------------------+
| ``journal.schema``               | Column types, millisecond precision, collations and nullability match the  |
|                                  | mapping. FAIL: the physical schema deviates; nothing is changed.           |
+----------------------------------+----------------------------------------------------------------------------+
| ``journal.indexes``              | Every mapped index exists, including ``idx_mi_execution_stats``. FAIL: an  |
|                                  | index is missing.                                                          |
+----------------------------------+----------------------------------------------------------------------------+
| ``tracking.status``,             | The tracking defaults; the integration diagnostics are available.          |
| ``tracking.integration``         |                                                                            |
+----------------------------------+----------------------------------------------------------------------------+
| ``tracking.identity_stamps``     | The native identity stamps. WARN: they are off, so flows and the detection |
|                                  | of inbox duplicates are limited.                                           |
+----------------------------------+----------------------------------------------------------------------------+
| ``tracking.inbox``               | Inbox duplicates are recorded as skipped executions. WARN: the native      |
|                                  | inbox has an unknown structure. SKIP: no inbox.                            |
+----------------------------------+----------------------------------------------------------------------------+
| ``tracking.outbox``              | The outbox transports are recognized. SKIP: no outbox.                     |
+----------------------------------+----------------------------------------------------------------------------+
| ``cache.reports``,               | The report, snapshot and worker pools: a temporary item is written, read   |
| ``cache.snapshots``,             | and deleted (it expires after 60 seconds anyway). FAIL: the pool is        |
| ``cache.workers``                | missing, cannot be written or read, or lives in the memory of one process. |
|                                  | WARN: the report pool is local to the host, or the pool is database-backed |
|                                  | and was not probed, because it may create its table on the first write.    |
+----------------------------------+----------------------------------------------------------------------------+
| ``lock.store``                   | The class of the lock store: none, process-local, host-local, shared and   |
|                                  | expiring, or shared and not expiring. FAIL: no store, or one that does not |
|                                  | lock across processes; the administrative actions, pause, trigger and      |
|                                  | prune are disabled. WARN: it locks on this host only.                      |
+----------------------------------+----------------------------------------------------------------------------+
| ``lock.probe``                   | A temporary lock is acquired, confirmed and released. FAIL: the store      |
|                                  | fails. WARN: a database-backed store is not probed.                        |
+----------------------------------+----------------------------------------------------------------------------+
| ``lock.budgets``                 | Only for expiring stores. FAIL: the time budget of one journal step is not |
|                                  | below ``locking.lease``, so pause, trigger and prune are disabled. WARN:   |
|                                  | transports without ``operation_timeout``, on which retry and remove are    |
|                                  | disabled.                                                                  |
+----------------------------------+----------------------------------------------------------------------------+
| ``transports.guard``             | Every message bus carries the sender guard. WARN: buses without it are not |
|                                  | used for administrative actions.                                           |
+----------------------------------+----------------------------------------------------------------------------+
| ``transports.<name>``            | Per transport: it can be created; its category, failure transport and      |
|                                  | aliases. FAIL: it cannot be created. WARN: administrative capabilities are |
|                                  | disabled, with their reasons.                                              |
+----------------------------------+----------------------------------------------------------------------------+
| ``serializer.<name>``            | Per transport: the stamp policy and the serializer. With a known           |
|                                  | serializer, a probe message is encoded and decoded in memory with the      |
|                                  | serializer chain of the transport. WARN: the serializer is unknown to the  |
|                                  | bundle, or the round trip failed or changed the message.                   |
+----------------------------------+----------------------------------------------------------------------------+
| ``serializer.mixed_trust``       | WARN: ``interop`` transports accept headers differently; keep producers of |
|                                  | different trust on separate transports.                                    |
+----------------------------------+----------------------------------------------------------------------------+
| ``serializer.type_names``        | Message classes with ``#[AsMessage(serializedTypeName: ...)]`` are         |
|                                  | registered for decoding by the Symfony serializer (loaded by the container |
|                                  | as resources). FAIL: such a class is routed to a transport that decodes    |
|                                  | with the Symfony serializer or the ``InteropSerializer``: it can be sent   |
|                                  | but not decoded. WARN: the serializer is unknown, or the class is only     |
|                                  | handled. Only explicitly routed and handled classes are checked, not       |
|                                  | routes by wildcard, interface or parent class; the PHP serializer decodes  |
|                                  | by class name.                                                             |
+----------------------------------+----------------------------------------------------------------------------+
| ``scheduler.status``             | SKIP: the integration is disabled, ``symfony/scheduler`` is not installed  |
|                                  | or the native scheduler is not active. FAIL: the scheduler could not be    |
|                                  | inspected.                                                                 |
+----------------------------------+----------------------------------------------------------------------------+
| ``scheduler.<schedule>``         | Per schedule: the provider resolves, the receiver is recognized, the task  |
|                                  | ids are valid and unambiguous, no pauses of missing tasks. FAIL: the       |
|                                  | provider failed. WARN: no receiver recognized (for example a DSN resolved  |
|                                  | only at runtime), or one of the other limits.                              |
+----------------------------------+----------------------------------------------------------------------------+
| ``scheduler.pauses``             | The pause store is readable and pause and resume are available. FAIL: it   |
|                                  | cannot be read. WARN: pause and resume are disabled.                       |
+----------------------------------+----------------------------------------------------------------------------+
| ``scheduler.trigger``            | Manual triggers are available. WARN: they are not, with the reason. SKIP:  |
|                                  | they are switched off (``scheduler.trigger.enabled: false`` or             |
|                                  | ``transports.enabled: false``).                                            |
+----------------------------------+----------------------------------------------------------------------------+
| ``scheduler.routing``            | Explains where scheduled runs and manual triggers process the messages of  |
|                                  | a task, from ``scheduler.use_messenger_routing`` and the trigger settings  |
|                                  | (see                                                                       |
|                                  | :ref:`Routing of scheduled runs and manual triggers <scheduler-routing>`). |
|                                  | PASS: the option is ``true`` or ``false``. WARN: it is not set (Symfony    |
|                                  | 8.2 reports a deprecation and changes the default in 9.0) or cannot be     |
|                                  | determined.                                                                |
+----------------------------------+----------------------------------------------------------------------------+
| ``scheduler.cron``               | FAIL: cron triggers are used but ``dragonmantank/cron-expression`` is      |
|                                  | missing.                                                                   |
+----------------------------------+----------------------------------------------------------------------------+
| ``scheduler.exclusions``         | WARN: entries of ``scheduler.trigger.excluded_tasks`` match no task.       |
+----------------------------------+----------------------------------------------------------------------------+
| ``operations.kill_switch``       | WARN: the bundle is disabled; nothing is tracked, the privacy boundaries   |
|                                  | of the transports stay active.                                             |
+----------------------------------+----------------------------------------------------------------------------+
| ``operations.retention``,        | The retention and the export limits, and whether XLSX is offered (it needs |
| ``operations.exports``           | ``openspout/openspout`` and ``ext-zip``). The exports need                 |
|                                  | ``vivace-project/exporter``, which the backend installs.                   |
+----------------------------------+----------------------------------------------------------------------------+

With the kill switch, the checks ``journal.status``, ``tracking.status``,
``cache.status``, ``lock.status``, ``transports.status``,
``serializer.status`` and ``scheduler.status`` report ``SKIP``.

The doctor never dispatches, sends, consumes or handles a message, calls no
message factory, writes no execution, runs no administrative action and
changes no schema or configuration. Its output contains no DSN, credential
or exception text, only exception classes. Notes at the end of the output
name limits that hold for every installation, for example that a local probe
cannot prove that other hosts reach the same cache and lock store, and that
the doctor cannot verify the cron job of the prune command.

The doctor is an installation check, not a monitoring system, and not a
security boundary: a warning never replaces a rule that the bundle enforces
at runtime.

messenger:insight:prune
-----------------------

The ``messenger:insight:prune`` command deletes executions and audit entries
according to the configured retention, or selected executions with filters.
Run it daily from cron:

.. code-block:: terminal

    $ php bin/console messenger:insight:prune --no-interaction

    # what the rules would delete now
    $ php bin/console messenger:insight:prune --dry-run

:doc:`Retention and Pruning </reference/retention>` lists all options and
explains the order of a run, the protected scheduler runs and the orphan
cleanup.

messenger:insight:schedule:list
-------------------------------

The ``messenger:insight:schedule:list`` command lists the schedules with
their receiver, whether they are stateful and locked, their pause, and their
tasks with the effective id, the trigger, the next regular dates, the trigger
capability and the last observed runs:

.. code-block:: terminal

    $ php bin/console messenger:insight:schedule:list

    # only schedules and tasks with an active pause
    $ php bin/console messenger:insight:schedule:list --paused

    $ php bin/console messenger:insight:schedule:list --format=json

The list also names pauses of tasks that are missing from their schedule and
pauses of schedules that are no longer registered. When the pause store
cannot be read, the command says "Pause state unknown" (in JSON:
``"pause_state": "unknown"``) and exits with ``1``: no pause is shown because
none could be read, not because none exists.

messenger:insight:schedule:pause
--------------------------------

The ``messenger:insight:schedule:pause`` command pauses a schedule, or one of
its tasks when you name it:

.. code-block:: terminal

    # the whole schedule, until it is resumed
    $ php bin/console messenger:insight:schedule:pause main

    # one task, for two hours
    $ php bin/console messenger:insight:schedule:pause main exports.cleanup --duration=2h --reason="slow database"

    # until a point in time
    $ php bin/console messenger:insight:schedule:pause main --task=exports.cleanup --until="2026-12-24T06:00:00+01:00"

It supports these options:

``--task``
    The task id, as an alternative to the second argument.
``--until``
    The end of the pause: a point in time (ISO 8601; UTC unless it names a
    time zone) or a duration.
``--duration``
    The end of the pause as a duration. Use either ``--until`` or
    ``--duration``.
``--reason``, ``--actor``
    The reason and the actor of the audit entry.

The end of the pause is stored in UTC to the second, rounded up. Pausing an
active pause again updates it and keeps its start and its counters.

messenger:insight:schedule:resume
---------------------------------

The ``messenger:insight:schedule:resume`` command removes the pause of a
schedule or of one task, exactly that scope: resuming a schedule keeps the
pauses of its tasks. Pauses of removed tasks or schedules can be resumed as
well:

.. code-block:: terminal

    $ php bin/console messenger:insight:schedule:resume main exports.cleanup

    # every stored pause, at most 1000 per call, with one audit entry
    $ php bin/console messenger:insight:schedule:resume --all

It accepts ``--task``, ``--all``, ``--reason`` and ``--actor``; name a
schedule or use ``--all``.

messenger:insight:schedule:trigger
----------------------------------

The ``messenger:insight:schedule:trigger`` command dispatches the messages of
one task once, asynchronously, with a new run id:

.. code-block:: terminal

    $ php bin/console messenger:insight:schedule:trigger main --task=exports.cleanup --reason="rerun after fix"

``--task`` is required. ``--transport`` names a target transport; it is
accepted only with ``scheduler.trigger.allow_transport_override`` and a
transport listed in ``scheduler.trigger.allowed_transports``. The command
accepts ``--reason`` and ``--actor`` as well. With
``transports.enabled: false``, manual triggers are not available and the
command exits with ``2``.

At most ``scheduler.trigger.max_messages`` messages are sent, and nothing is
sent when the task generates more. "Triggered" means sent, not processed. A
paused task can be triggered; the output notes the pause. See
:doc:`Scheduler Integration </reference/scheduler>` for the rules.
