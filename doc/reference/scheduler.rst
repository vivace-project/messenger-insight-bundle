Scheduler Integration
=====================

When your application uses the `Symfony Scheduler`_, the bundle records which
run of which task produced a message, shows your schedules with their next
dates and observed runs, and lets authorized users pause schedules and tasks
and trigger a task by hand. It builds on the native scheduler only: it has no
scheduler engine, task runner, cron mechanism or background process of its
own, and it never changes the configuration of the native scheduler.

The integration needs the package ``symfony/scheduler``; cron triggers need
``dragonmantank/cron-expression`` as well.

Activation
----------

``scheduler.enabled`` takes three values:

``auto`` (default)
    The integration starts when ``symfony/scheduler`` is installed and the
    native scheduler is active with Messenger.
``true``
    The integration must start: without the package or without an active
    native scheduler, building the container fails.
``false``
    The integration of the bundle is off; the native scheduler works as
    before.

Without the package, no scheduler service, class or command of the bundle
exists. The four ``messenger:insight:schedule:*`` commands exist only while
the integration is active.

Task Identity
-------------

The bundle identifies a task by the name of its schedule and a task id. The
native id of a ``RecurringMessage`` changes when you change the parameters of
its message or its trigger expression. To keep the history of a task across
such changes, give the task an explicit id with a ``ScheduleTaskIdStamp``::

    // src/Scheduler/MainSchedule.php
    namespace App\Scheduler;

    use App\Message\CleanUpExports;
    use Symfony\Component\Messenger\Envelope;
    use Symfony\Component\Scheduler\Attribute\AsSchedule;
    use Symfony\Component\Scheduler\RecurringMessage;
    use Symfony\Component\Scheduler\Schedule;
    use Symfony\Component\Scheduler\ScheduleProviderInterface;
    use Vivace\MessengerInsightBundle\Stamp\ScheduleTaskIdStamp;

    #[AsSchedule('main')]
    final class MainSchedule implements ScheduleProviderInterface
    {
        public function getSchedule(): Schedule
        {
            return (new Schedule())->add(
                RecurringMessage::cron('15 3 * * *', new Envelope(
                    new CleanUpExports(),
                    [new ScheduleTaskIdStamp('exports.cleanup')],
                )),
            );
        }
    }

A task id has 1 to 255 characters: letters, digits and ``.``, ``_``, ``:``
and ``-``, starting with a letter or a digit. Ids are compared exactly. An
invalid explicit id is ignored, the native id applies, and the inspection
reports it. The explicit id applies when the static message provider of the
task names exactly one distinct valid id; otherwise, and for ids that only a
dynamic provider creates, the native id applies. When two tasks of a schedule
end up with the same id, both are marked ``ambiguous`` and refused for pause
and trigger.

Inspection
----------

The schedules page of the backend, ``messenger:insight:schedule:list`` and the
service ``Vivace\MessengerInsightBundle\Scheduling\ScheduleInspector`` show
for each schedule its receiver, whether it is stateful and uses a lock, and
its tasks with the effective id, the trigger, the time zone and the next five
regular dates (``scheduler.history.next_runs``).

The next dates are computed on an isolated copy of the trigger. They are not
the native catch-up queue and no guarantee. The dates of periodic triggers
without a start date, of callback triggers and of your own trigger classes
are unknown; a jitter is shown as a span; dates around a change of daylight
saving time carry their offset.

Inspecting a schedule calls ``getSchedule()`` of its provider once and, for
every task, ``getId()`` of its message provider and the string form of its
trigger, so keep providers and triggers free of business side effects. The
bundle never calls message factories, that is the messages of callback and
of your own message providers, to inspect them.

Runs and History
----------------

Every observed native triggering of a task gets a **run id**, a UUIDv7.
All messages of one triggering share it, and each of them has a trace of its
own. The bundle sets the run only in the scheduler step that it positively
identifies as the original delivery of the registered schedule receiver.
The executions of a run carry:

* the fields ``schedule_run_id``, ``schedule_name``, ``schedule_task_id``,
  ``schedule_triggered_at`` and ``schedule_manual``;
* the reserved tags ``schedule``, ``schedule:<schedule>`` and
  ``schedule:<schedule>:<task>``, and ``manual`` for a manual trigger.

Only the integration sets these fields and tags. Retries keep the run;
follow-up messages start a trace of their own without it. The run history
(``ScheduleHistoryProvider``, at most ``scheduler.history.list_limit`` runs,
50 by default) is built from the journal: it shows the runs the bundle
observed, and its completeness is unknown.

Pausing and Resuming
--------------------

You pause a whole schedule or one task, optionally until a point in time,
in the backend, with ``messenger:insight:schedule:pause`` or with the service
``PauseManager``. While a pause is active, a run that the scheduler starts is
recorded as a ``skipped`` execution instead of being processed:

.. code-block:: terminal

    $ php bin/console messenger:insight:schedule:pause main exports.cleanup --duration=2d --reason="migration"
    $ php bin/console messenger:insight:schedule:resume main exports.cleanup

The schedule and its tasks are separate scopes: resuming removes exactly the
scope you name, so resuming a schedule keeps the pauses of its tasks.
Pausing an active pause again keeps its start and its counters; pausing after
the pause expired starts a new generation. The end of a pause
(``resume_at``) is stored in UTC to the second, rounded up.

A pause acts only in the original scheduler step of a delivery:

* messages that were already sent, are running or are retried are never
  touched;
* the message factory of a task may already have run;
* other listeners of the native ``PreRunEvent`` and callbacks of the schedule
  are not necessarily suppressed.

Each process reads the pause state from the journal and reuses it for
``scheduler.pause.cache_ttl`` seconds (5, measured with a monotonic clock),
so a change reaches the other processes within that time, not at once. When
the pause store fails, the last known state applies, including its expiry;
without a known state, ``scheduler.pause.initial_failure_strategy`` decides:
``allow`` lets the run proceed, ``deny`` skips it. The scheduler step has a
circuit breaker of its own, with the settings of the journal.

Pause and resume take a lock and write their audit entry before they change
anything. ``--all`` resumes every stored pause, at most 1000 per call. Pauses
of tasks that no longer exist are removed only explicitly, with
``messenger:insight:prune --orphan-pauses`` (see
:doc:`Retention and Pruning </reference/retention>`).

Triggering a Task Manually
--------------------------

A manual trigger dispatches the messages of a task once, outside its
schedule, in the backend, with ``messenger:insight:schedule:trigger`` or with
the service ``TaskTrigger``:

.. code-block:: terminal

    $ php bin/console messenger:insight:schedule:trigger main --task=exports.cleanup

The trigger takes a lock, resolves the task again, writes a durable audit
entry and creates a new run id. It sends at most
``scheduler.trigger.max_messages`` messages (100): when a task generates
more, this is detected before the first send and nothing is sent. Before the
first send, the routing of every message is checked: the transports named by
the task, else the asynchronous routing of the message, else
``scheduler.trigger.default_transport``; without any of them, the trigger is
refused. The sender safeguard of the administrative actions applies (see
:doc:`Transports and Actions </reference/transports>`), and the lock is
confirmed before every send. A manual trigger of a paused task is allowed.

A manual trigger is not a native run: it adds no
``ScheduledStamp``, dispatches no native scheduler event, does not move the
checkpoint of a stateful schedule and does not simulate native callbacks.
Exclude tasks that depend on these with ``scheduler.trigger.excluded_tasks``.
Tasks whose messages come from callback or your own message providers run
your code to generate them; they can be triggered only with
``scheduler.trigger.allow_dynamic_providers: true``. "Triggered" means sent,
not processed.

To let users choose the target transport of a trigger, enable
``scheduler.trigger.allow_transport_override`` and list the transports in
``scheduler.trigger.allowed_transports``.

.. _scheduler-routing:

Routing of Scheduled Runs and Manual Triggers
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

Where a scheduled run processes the messages of a task depends on the native
option ``scheduler.use_messenger_routing``:

* ``true``: scheduled messages follow the Messenger routing of their class,
  like any other dispatched message; a class without a sender runs in the
  scheduler worker.
* ``false``: scheduled messages run in the scheduler worker, except tasks
  that wrap their message in a ``RedispatchMessage``.
* not set: Symfony 8.2 behaves as with ``false`` and reports a deprecation;
  from Symfony 9.0 the default is ``true``.

Transports named on a task (the transports of a ``RedispatchMessage`` or a
``TransportNamesStamp``) win in every case.

A manual trigger never runs a task in the scheduler worker; it always sends
its messages: to the transport chosen for the trigger (only with
``scheduler.trigger.allow_transport_override``), else to the transports named
on the task, else along the Messenger routing of the class, else to
``scheduler.trigger.default_transport``; with ``null`` there, the trigger is
refused. A manual trigger can therefore process a task on another worker than
its scheduled runs: with ``false`` or without the option for every task that
runs in the scheduler worker, with ``true`` only for a class without a
sender. The bundle neither changes this native configuration nor applies its
own routing.

The doctor explains the effective setting in the check ``scheduler.routing``
(:doc:`Console Commands </reference/console>`). Which tasks name transports
is not inspected, as that would generate the task messages.

Limits
------

* A scheduler transport whose DSN is resolved only at runtime
  (``%env(...)%``) is not recognized. For its schedule, the pause does not
  act and no run id or scheduler tag is recorded; trigger and inspection
  work. The behavior is safe: no message is skipped when the assignment is
  unclear. ``messenger:insight:doctor`` shows the schedule without a
  receiver. Use literal ``schedule://<name>`` DSNs.
* When the native scheduler triggers a task twice, both runs stay visible as
  separate runs. A stateful schedule may catch up runs after an outage during
  a pause.

Configuration
-------------

.. code-block:: yaml

    # config/packages/vivace_messenger_insight.yaml
    vivace_messenger_insight:
        scheduler:
            enabled: auto                     # auto, true or false
            trigger:
                enabled: true
                default_transport: async      # null refuses tasks without asynchronous routing
                allow_transport_override: false
                allowed_transports: []
                excluded_tasks: []            # "<schedule>" or "<schedule>:<task id>"
                max_messages: 100             # 1 to 100
                allow_dynamic_providers: false
            pause:
                cache_ttl: 5
                initial_failure_strategy: allow   # allow or deny
            history:
                list_limit: 50
                next_runs: 5

Manual triggers need the transport integration: with
``transports.enabled: false`` they are not available.

.. _`Symfony Scheduler`: https://symfony.com/doc/current/scheduler.html
