The Backend
===========

The backend shows the journal, your transports, workers and schedules in your
Vivace admin, and lets authorized users act on them. It is optional: it needs
``vivace-project/admin-orm-bundle`` and ``vivace-project/adminlte-theme-bundle``,
see :doc:`Installation </getting_started/installation>`. It consists of native
pages of the Vivace admin in the layout of ``vivace-project/adminlte-theme-bundle``
(AdminLTE 4 with Bootstrap 5.3), Twig templates, charts rendered on the
server as SVG and a small script with two Stimulus controllers, one to copy
values and one to refresh the live areas. Light and dark mode come from the
theme. The texts are available in English and German (translation domain
``VivaceMessengerInsightBundle``).

The backend is active when ``admin.enabled`` is ``true`` (the default), the
kill switch is off and VivaceAdminBundle, TwigBundle and SecurityBundle are
registered. :doc:`Installation </getting_started/installation>` shows how to
import its routes and assign its roles.

Pages
-----

The pages appear in the menu group ``admin.menu_group`` (``Messenger``) of
the sidebar of the admin:

Dashboard
    The key figures of the last 24 hours, the throughput per hour, the
    workers, the transports, the latest failures and the latest executions.
    Live areas are fragments that the browser reloads; every fragment is sent
    with ``Cache-Control: no-store`` and checks the role of the user on every
    request.

Executions
    The admin ``vivace_messenger_insight.admin.execution``. The list is
    sorted by ``finished_at`` and ``id``, newest first, and shows 25, 50 or
    100 rows (50 by default). It pages with a cursor instead of an offset and
    never counts all rows, so that it stays fast on large journals. The cursor is bound to the filter and protected
    by an HMAC; the filters are part of the URL. The detail page shows the
    error, the handlers, the payload (only when it was captured and the user
    has the payload role), the timeline of the trace, the flow, the scheduler
    run and the other executions of the same message, each with at most 200
    rows and a visible note when there are more. From a failed execution you
    can search the failure transports for the stored message. Users with the
    delete role delete executions, one or at most 100 at a time, after a
    confirmation; each deletion is audited first.

Transports
    The transports, failure transports and outboxes with their counts (see
    :doc:`Transports and Actions </reference/transports>`), the consumers
    observed on them, and their messages. Retry and remove appear only where
    the transport, the configuration and the role of the user allow them.

Workers
    The worker processes observed in the worker registry, with their
    activity, their freshness and the counters since their start. A worker
    shown as stale has not been observed for ``workers.stale_after``
    seconds; that is no proof that the process has died.

Schedules
    The schedules and their tasks, pauses, next regular dates and observed
    runs, with the actions pause, resume and trigger (see
    :doc:`Scheduler Integration </reference/scheduler>`).

Statistics
    Key figures, series and groups of the journal (see below).

Audit
    The admin ``vivace_messenger_insight.admin.audit``: every administrative
    action with its actor, reason, details and result. It is read only and
    can be exported.

With ``workers.enabled: false``, ``transports.enabled: false`` or without an
active scheduler integration, the matching menu entry, page, fragment and
block do not exist.

Actions on transports and schedules are forms that are sent with POST and a
CSRF token. The first POST shows a confirmation page and changes nothing; only
the confirmed POST performs the action. The result appears on the page of the
action.

Filters
-------

The list of executions, the statistics and the exports share one filter:

* the period (the last 7 days by default);
* the outcome, the message class, the transport (``-`` for executions without
  a transport), the bus, the mode and the deployment;
* a tag (hierarchical: ``billing`` also finds ``billing:invoice``) and a text
  the label contains;
* the error class and a text the error message contains;
* the trace, correlation or message id;
* a prefix of the worker name (``host:pid``), or the exact worker id;
* a minimum run time and a minimum attempt;
* the scheduler run, schedule and task, and the skip reason.

Some filters cannot use an index and read every row of the period: the
label text, the tag, the worker prefix, the error text and the exact worker
id. These **expensive filters** need a period that starts at a known point
and lasts at most 7 x 24 hours of actual duration; a longer or open period is
refused with a visible message. A calendar week in which daylight saving time
ends lasts 169 hours and is therefore refused.
The exact identities (trace, correlation and message id, scheduler run) use
indexes and have no such limit.

The same rules apply to the statistics, the exports and the public read
services. An invalid value is refused with a message, never ignored. The
selection lists of the filter suggest the values of the last 24 hours (at
most 200 per field, refreshed every five minutes); they never restrict the
values you can enter.

Statistics
----------

The statistics count handled, failed, retrying and skipped executions and the
attempts (without skips), and compute the completion failure rate, the
attempt failure rate, the retry rate and the throughput. A rate with a
denominator of 0 is unknown, never 0 %. For the wait time, the queue latency,
the run time and the memory, they show the average and the maximum with the
number of values; missing values are left out, not counted as 0.

The period is evaluated in UTC; the buckets of a series follow your time zone
(``admin.timezone``), including the changes of daylight saving time, with at
most 120 buckets. Groups by message class, transport, root tag, mode and
deployment can be sorted by ten key figures.

**Root-tag groups** are available only for periods of at most 24 hours. An execution with several tags counts once for
each of its root tags, so the groups overlap: the total is computed
separately and is not the sum of the rows.

The figures come from snapshots that are shared between users and processes
and recomputed by one process at a time. A snapshot that is out of date shows
its computation time; an unavailable one says so.

Exports
-------

+---------------------+----------------------+---------------------------------------------------+----------------------+
| Export              | Formats              | Role                                              | Audit                |
+=====================+======================+===================================================+======================+
| Executions (the     | CSV, JSON, XLSX      | ``ROLE_MESSENGER_INSIGHT_ADMIN_EXECUTION_EXPORT`` | one entry            |
| filtered list)      |                      | and the list role                                 | ``execution_export`` |
+---------------------+----------------------+---------------------------------------------------+----------------------+
| Audit (the filtered | CSV, JSON            | ``ROLE_MESSENGER_INSIGHT_ADMIN_AUDIT_EXPORT`` and | one entry            |
| list)               |                      | the audit list role                               | ``audit_export``     |
+---------------------+----------------------+---------------------------------------------------+----------------------+
| Statistics (a group | CSV                  | ``ROLE_MESSENGER_INSIGHT_VIEW``                   | none (aggregates     |
| table)              |                      |                                                   | only)                |
+---------------------+----------------------+---------------------------------------------------+----------------------+

XLSX needs the package ``openspout/openspout`` 5 and the PHP extension
``zip``. Without them the backend offers CSV and JSON only, refuses an XLSX
request and ``messenger:insight:doctor`` names XLSX as not offered:

.. code-block:: terminal

    $ composer require openspout/openspout:^5.0

Content
    The columns of the list, every id (execution, trace, message,
    correlation, causation, worker, scheduler run), the error class and the
    error message. An export **never** contains payloads, handler results,
    stack traces or error details, also not for users with the payload role.
    The audit export contains the stored, bounded details of each entry,
    including the reason of the actor.

Limits
    CSV and JSON have at most 100,000 rows, XLSX 25,000
    (``export.csv_limit``, ``export.json_limit``, ``export.xlsx_limit``). A
    larger result is not exported: a page explains the limit and offers an
    explicitly confirmed export of the newest rows up to the limit, marked in
    the file name (``...-newest-<limit>.csv``) and in the audit entry. Rows
    are never cut silently. An empty result exports nothing.

Audit first
    The execution and audit exports are POST requests with a CSRF token. The
    audit entry is stored durably before the first byte is sent; without it,
    nothing is exported. Its completion records the number of rows and
    whether the export was limited. ``success`` means that the file was
    produced completely, not that the browser received all of it; a client
    that disconnects is recorded as aborted. Nothing is retried
    automatically.

Formula injection
    In CSV and XLSX, every text whose first character after leading spaces or
    control characters is ``=``, ``+``, ``-`` or ``@`` (also in their
    full-width forms), or that starts with a tab or a carriage return, gets a
    leading apostrophe, so that a spreadsheet shows it as text. XLSX text
    cells are written as text, never as formulas. Quoting alone does not
    protect against formulas. JSON keeps the values and their types
    unchanged: programs that read it must treat the values as data.

Consistency and failures
    The export contains the rows that existed when it was counted; later rows
    are not part of it, and rows deleted meanwhile are missing. A failure
    after the start leaves a visibly incomplete file (a last CSV row
    ``#export_incomplete``, unterminated JSON or no XLSX) and a failed audit
    completion.

Memory
    Rows are read in batches of 500 and streamed. XLSX is written through
    OpenSpout into a temporary directory that is always removed. CSV follows
    RFC 4180: comma, UTF-8 with a byte order mark, CRLF.

Statistics CSV
    One row per group, the separately computed total
    (``total_separately_computed`` for overlapping root tags) and a marker row
    when there are more groups than were loaded; ``-`` stands for the group
    without transport or tags.

Roles
-----

=================================================  ============================================
Role                                               Grants
=================================================  ============================================
``ROLE_MESSENGER_INSIGHT_VIEW``                    The dashboard, transports, workers,
                                                   schedules and statistics (with their CSV)
``ROLE_MESSENGER_INSIGHT_ADMIN_EXECUTION_LIST``    The list of executions
``ROLE_MESSENGER_INSIGHT_ADMIN_EXECUTION_VIEW``    The detail page of an execution
``ROLE_MESSENGER_INSIGHT_ADMIN_EXECUTION_DELETE``  Deleting executions
``ROLE_MESSENGER_INSIGHT_ADMIN_EXECUTION_EXPORT``  Exporting executions
``ROLE_MESSENGER_INSIGHT_PAYLOAD``                 Stored and live payloads
``ROLE_MESSENGER_INSIGHT_RETRY``                   Retrying transport messages
``ROLE_MESSENGER_INSIGHT_REMOVE``                  Removing transport messages
``ROLE_MESSENGER_INSIGHT_PAUSE``                   Pausing and resuming schedules and tasks
``ROLE_MESSENGER_INSIGHT_TRIGGER``                 Triggering tasks
``ROLE_MESSENGER_INSIGHT_ADMIN_AUDIT_LIST``        The audit list
``ROLE_MESSENGER_INSIGHT_ADMIN_AUDIT_VIEW``        The detail page of an audit entry
``ROLE_MESSENGER_INSIGHT_ADMIN_AUDIT_EXPORT``      Exporting the audit
``ROLE_MESSENGER_INSIGHT_ADMIN``                   All roles above
=================================================  ============================================

The roles are checked on the server for every page, fragment, block, detail,
related query, action and export. :doc:`Security and Privacy </reference/security>`
explains the rules, for example which roles an action needs together.

Dashboard Blocks
----------------

The bundle provides four blocks for the dashboard of your admin:
``vivace_messenger_insight.block.kpi`` (key figures),
``vivace_messenger_insight.block.workers``,
``vivace_messenger_insight.block.queues`` (transports) and
``vivace_messenger_insight.block.failures`` (latest failures). The key figures
and the failures need a full-width column, the workers and the transports fit
into half of it:

.. code-block:: yaml

    # config/packages/vivace_admin.yaml
    vivace_admin:
        dashboard:
            blocks:
                - { type: vivace_messenger_insight.block.kpi, position: top, class: col-12 }
                - { type: vivace_messenger_insight.block.workers, position: left, class: col-md-6 }
                - { type: vivace_messenger_insight.block.queues, position: right, class: col-md-6 }
                - { type: vivace_messenger_insight.block.failures, position: bottom, class: col-12 }

A block shows nothing to users without ``ROLE_MESSENGER_INSIGHT_VIEW``.

Configuration
-------------

.. code-block:: yaml

    # config/packages/vivace_messenger_insight.yaml
    vivace_messenger_insight:
        admin:
            enabled: true
            # the menu group in the sidebar of the admin
            menu_group: Messenger
            # adds ROLE_MESSENGER_INSIGHT_ADMIN with all roles to the role hierarchy
            role_hierarchy: true
            # dates, calendar periods and statistics buckets; null: the PHP default
            timezone: null
        export:
            csv_limit: 100000
            json_limit: 100000
            xlsx_limit: 25000

``admin.enabled: false`` removes every backend service; tracking, the journal
and the commands are not affected, and the route import stays valid without
any route.
