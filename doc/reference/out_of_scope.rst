Out of Scope
============

VivaceMessengerInsightBundle records executions, shows transports, workers
and schedules, and offers a small set of safe administrative actions. Some
features are left out of this version on purpose. Most of them need data the
bundle does not collect yet, add tables or writes to every execution, or only
make sense once real installations show the need. The bundle contains no
preparatory code for them: no alert interfaces, alert tables, alert events,
check command, health route or alerts block.

The entries below are candidates, not promises. Entries numbered ``V2`` form
the proposed next step; entries numbered ``V2+`` are candidates for later
versions, built only when there is a concrete need. Before an entry is built,
its need, the data volume, the supported Symfony versions, its security and
its effort are assessed again. The numbers are stable: other pages refer
to them.

Alerting and Health
-------------------

.. _v2-01:

V2-01: Alert Rules and Evaluation
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

A central evaluation that detects problems from the read services of the
bundle, starting with nine rules: messages in a failure transport, a backlog,
messages without a consumer, a silent worker, processing that seems stalled,
a high failure rate, an idle scheduler, journal errors and a long pause. It
would run every minute from cron or a systemd timer, never from the scheduler
it watches. It needs persistent states and validated rules first.

.. _v2-02:

V2-02: Notifications, State Changes and Reminders
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

Optional notification channels (for example e-mail, chat or SMS through the
Symfony Notifier), sent independently of the transport being watched, with a
message when an alert becomes active, reminders while it stays active and one
all-clear. It depends on :ref:`V2-01 <v2-01>` and :ref:`V2-03 <v2-03>`.

.. _v2-03:

V2-03: Persistent Alert States
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

Alert states that survive a cache reset, with deduplicated transitions and a
visible age of the data. They need a schema of their own, which this version
does not have: it keeps exactly three tables.

.. _v2-04:

V2-04: Health Endpoint
~~~~~~~~~~~~~~~~~~~~~~

A secured, read-only endpoint for external monitoring such as Uptime Kuma,
Zabbix or Icinga, with compact status data (``ok``, ``warning``,
``critical``, ``unknown``) and no payloads, errors or user data. It would be
off by default and protected by a token; it needs the evaluated alert states
first.

.. _v2-05:

V2-05: Alerts Block and Alert Events
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

A dashboard block that shows the last evaluated alert state, and events when
an alert is raised or resolved. Both read the states of :ref:`V2-01 <v2-01>`
and :ref:`V2-03 <v2-03>`.

Candidates for Later Versions
-----------------------------

.. _v2-06:

V2+-06: Extended Alert History
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

A history of alerts, notification attempts and diagnostics, if alerting
shows the need for it.

.. _v2-07:

V2+-07: Maintenance Mode, Silence and Acknowledgment
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

Deliberate suppression of notifications, for example during maintenance,
without ever reporting a false all-clear.

.. _v2-08:

V2+-08: Extended Escalation and Incident Integration
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

Escalation chains and connections to incident tools, only on concrete demand.

.. _v2-09:

V2+-09: Extended Inbox and Outbox Monitoring
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

Count and age of native inbox and outbox entries, relay errors, relay latency
and their retention. This version tracks them compatibly only: positively
detected inbox duplicates are recorded as skips, the enqueue time is taken at
the relay, and a relay is no execution.

.. _v2-10:

V2+-10: Pre-Aggregated Statistics
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

Aggregate tables for when direct ``GROUP BY`` queries are too slow at real
volumes, behind the same ``StatisticsProvider`` API. This version aggregates
from the journal and tries cheaper steps first.

.. _v2-11:

V2+-11: Percentiles and Median in the Statistics
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

Latency distributions (median, P95, P99) as product statistics. The
statistics of this version show counts, rates, averages and maxima.

.. _v2-12:

V2+-12: Error Grouping and Fingerprints
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

Grouping of recurring errors with first and last occurrence, number of
occurrences, the deployment they belong to, and links to the executions.

.. _v2-13:

V2+-13: Queue Age and Backlog Trends
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

The oldest message actually waiting, historical counts and an estimated drain
time, only where the data are reliable. This version shows the native count
of each transport, unknown instead of 0, and no queue age.

.. _v2-14:

V2+-14: Transport-Specific Adapters
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

Broker-specific figures (ready, delayed, in flight, consumers) instead of a
generic and imprecise derivation. This version detects no physical topology
and uses no name heuristics.

.. _v2-15:

V2+-15: Persistent Start and End Journal
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

A record when an execution starts, to observe interrupted processing more
completely. It would add writes to every execution and needs a
reconciliation; this version records an execution when it ends and has no
shutdown capture.

.. _v2-16:

V2+-16: Trace Table and Atomic Attempt Reservation
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

A separate trace table or an atomic reservation of attempt numbers, only if
statistics per logical message or a stricter count are needed. This version
counts attempts without a registry, on a best-effort basis.

.. _v2-17:

V2+-17: Normalized Tag Tables
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

Separate tables for tags, if filters on tag paths or JSON groupings prove
too slow and measurements show the need for an index.

.. _v2-18:

V2+-18: Separate Retention of Details
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

Keeping payloads, handler data and stack traces for a shorter time than the
metadata of an execution. This version prunes whole executions, by outcome.

.. _v2-19:

V2+-19: Saved Filters
~~~~~~~~~~~~~~~~~~~~~

Named filters for recurring support and analysis views.

.. _v2-20:

V2+-20: Automatic Redaction Rules
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

Built-in redaction rules, only on demand. This version redacts through
``NullDataRedactor`` or your own ``DataRedactorInterface`` implementation.

.. _v2-21:

V2+-21: Statistics per Message and Trace Retention
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

Statistics across the whole life of a message (cohorts, success on the first
attempt, recovery) and the retention of complete traces. The semantics of
deliveries and fan-out need a new assessment first, including the breaks of
trace and attempt at ``none`` transports.

.. _v2-22:

V2+-22: Complete Life Cycle of Schedule Runs
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

A run table with the expected messages of a run, and detection of missing or
unobserved runs. This version shows an observed run history with unknown
completeness and keeps no run registry.

.. _v2-23:

V2+-23: Historical Pause Intervals
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

A history of pauses, to control native catch-up runs also after a worker
outage during a pause. The semantics must be validated first; this version
keeps no pause history.

.. _v2-24:

V2+-24: Asynchronous Export Jobs
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

Large exports produced in the background instead of during a long HTTP
request. Retention, authorization and the security of the produced files need
a design of their own; this version streams exports within row limits.

.. _v2-25:

V2+-25: Historical Worker Metrics and Life Cycles
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

A history of workers and their figures, if its operational use is proven,
still without managing worker processes. This version shows operational
counters since the start of a worker.

.. _v2-26:

V2+-26: Optional API and Backend Extensions
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

A REST API, saved views, a dashboard block for schedules, a timeline of
flows, inherited tags or a detailed display of stamps (the message view of a
transport lists only their class names), each only on confirmed demand.

.. _v2-27:

V2+-27: Partitioning, Archiving and Bundled Inserts
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

Only for measured bottlenecks. Compatibility with MySQL and MariaDB, the risk
of data loss and the fail-open behavior of tracking must be checked first.

.. _v2-28:

V2+-28: Export Writers of a Shared Exporter Package
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

The generic CSV and XLSX writers and the formula protection move to a shared
exporter package, and the bundle switches to its writers once a released
version of that package meets the requirements. The bundle removes its own
writers only when they are fully replaced; the export rules specific to
Messenger Insight stay in the bundle. Until then, this version keeps its own
writers, and OpenSpout stays optional.

Not Planned
-----------

The following features are dropped for good, without preparatory
interfaces:

* OpenTelemetry and Prometheus;
* a dashboard across several projects; the bundle works within one
  application;
* management of worker processes: no remote start, stop or scaling.

These features are not planned either, and are not candidates of the list
above: an own Messenger, scheduler, inbox or outbox engine; generic broker
management; a payload editor; creating messages; moving messages freely
between transports; canceling running handlers; pausing a transport by
hand; an own cron calculation; automatic catch-up by the bundle; a graphical
scheduler editor; an own CSS or single-page application infrastructure; a
general plugin engine; GraphQL; a complete reconstruction of flows across
systems; guaranteed distributed retry transactions. Purging a whole queue and
unlimited mass operations are deliberately not part of this version.

Some concerns stay with your application and its operation: business
idempotency, protection against overlapping runs, your privacy requirements
and the management of your infrastructure.
