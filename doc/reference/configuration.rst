Configuration
=============

The bundle is configured under the ``vivace_messenger_insight`` key, usually
in ``config/packages/vivace_messenger_insight.yaml``. Every option has a
default, and most applications change only a few of them. The other chapters
explain the options of their topic; this page shows how the configuration is
organized, the settings you are most likely to change, the bounds of all
values and the full configuration reference.

The configuration is validated when the container is built. An invalid value
fails the build with a message that names the option; the bundle never
replaces a value that is out of bounds by the nearest allowed one. There are
no alert or health options and no configurable table names.

How the Configuration Is Organized
----------------------------------

=======================  ======================================================
Key                      What it configures
=======================  ======================================================
``enabled``              The kill switch of the bundle
``application_version``  The version of your deployment, recorded with every
                         execution and every worker
``limits``               The size limits of captured data
``tracking``             Which messages are tracked, what is captured, the
                         report channel of parallel workers
``journal``              The journal connection, its time budgets, the retry
                         and the circuit breaker
``mailer``               Labels and tags of mail messages
``workers``              The worker registry in the cache
``locking``              The lock store of the administrative actions
``transports``           Stamp policies, interop headers, inspection and the
                         administrative actions
``scheduler``            The scheduler integration
``flow``                 The limits of the correlation flow
``retention``            How long executions and audit entries are kept
``prune``                Batches and time budget of the prune command
``export``               Row limits of the exports
``admin``                The backend
=======================  ======================================================

Durations
~~~~~~~~~

Options that take a duration, and the commands of the bundle, accept a number
followed by a unit: ``15s`` (seconds), ``5min`` (minutes), ``2h`` (hours),
``14d`` (days), ``2w`` (weeks) or ``3m`` (months of 30 days). ``m`` is always
a month; write minutes as ``min``. The other time options, such as
``journal.timeouts.read`` or ``workers.stale_after``, are plain numbers of
seconds.

Switching the Bundle Off
------------------------

``enabled`` is the kill switch of the bundle:

.. code-block:: yaml

    # config/packages/vivace_messenger_insight.yaml
    vivace_messenger_insight:
        enabled: false

With ``enabled: false``, nothing is tracked or written to the journal and no
runtime service of the bundle exists; only ``messenger:insight:doctor``
remains. The Doctrine mapping, the public stamp classes and the privacy
boundaries of the transports stay (see
:doc:`Security and Privacy </reference/security>`).

The option is a static boolean: an environment placeholder such as
``%env(bool:INSIGHT_ENABLED)%`` is refused, because the services are
registered when the container is built and a placeholder would switch nothing
at runtime. After a change, rebuild the container (clear or warm up the cache
in your deployment) and restart every worker.

The Journal Connection
----------------------

The journal is written through a connection of its own, so that a journal
write never joins a transaction of your business code:

.. code-block:: yaml

    # config/packages/vivace_messenger_insight.yaml
    vivace_messenger_insight:
        journal:
            # "auto" derives the connection from the one of the entity manager
            connection: auto
            entity_manager: default
            timeouts:
                connect: 2
                read: 5
                lock_wait: 2

With ``connection: auto``, the bundle declares a Doctrine connection named
``messenger_insight_journal`` with the settings of the connection of
``entity_manager``: the same driver, credentials, server version and driver
options, but without logging, profiling, persistent connections, read
replicas or a wrapper class, and with auto-commit on. If your application
already configures a connection under that name, the build fails.

Alternatively, set ``connection`` to the name of a connection you configure
yourself. It must be dedicated to the journal: the build fails when it is the
default connection or the connection of an entity manager, when it is
persistent, disables auto-commit or uses read replicas. Set ``logging: false``
and ``profiling: false`` on it, otherwise Doctrine may record SQL parameters
with journal data. :doc:`Installation </getting_started/installation>`
shows both variants and the migration of the three tables.

The ``timeouts`` are budgets per SQL operation in seconds, not a total
duration of a journal write. ``journal.retry`` repeats a failed insert at most
once with the same execution id, and ``journal.circuit_breaker`` stops all
insert attempts for ``cooldown`` seconds after ``failure_threshold``
consecutive failures. :doc:`Tracking </reference/tracking>` explains how the
journal stays out of the way of your message processing.

What Is Tracked and Captured
----------------------------

Asynchronous processing by workers is tracked by default, synchronous
processing is not. Payloads and handler results are never captured unless you
enable it:

.. code-block:: yaml

    # config/packages/vivace_messenger_insight.yaml
    vivace_messenger_insight:
        tracking:
            async: true
            sync: false
            # classes or interfaces that are never tracked
            exclude:
                - App\Message\Ping
            capture_payload: false
            capture_handler_results: false
        limits:
            # lower than the default of 65536
            payload_bytes: 16384

The options under ``limits`` may only be lowered: their defaults are the
largest values the bundle accepts. :doc:`Tracking </reference/tracking>`
explains the attributes and stamps that override these defaults per message.

Several Hosts: Cache Pools and Lock Store
-----------------------------------------

The bundle keeps short-lived data in cache pools and coordinates the
administrative actions with Symfony Lock. The defaults work on one host: the
report channel of parallel workers uses a filesystem pool, the worker
registry, the transport counts and the statistics snapshots use the adapter of
``cache.app``, and the locks use the default lock resource of the framework.
When workers or web servers run on several hosts, these must be shared, for
example in Redis:

.. code-block:: yaml

    # config/packages/framework.yaml
    framework:
        cache:
            app: cache.adapter.redis
            default_redis_provider: '%env(REDIS_URL)%'
            pools:
                cache.messenger_insight.reports:
                    adapter: cache.adapter.redis
        lock: '%env(LOCK_DSN)%'

All hosts of one installation need the same cache namespace
(``framework.cache.prefix_seed``). ``FlockStore`` and ``SemaphoreStore`` lock on
one host only.

A lock in an expiring store (Redis, a database, ...) can run out while an
action waits for a transport. With such a store, retry and remove are
available on a transport only when you declare how long its native operations
take at most, below ``locking.lease``:

.. code-block:: yaml

    # config/packages/vivace_messenger_insight.yaml
    vivace_messenger_insight:
        locking:
            store: default
            lease: 30.0
        transports:
            overrides:
                async:
                    operation_timeout: 10
                failed:
                    operation_timeout: 10

``operation_timeout`` is a declaration of your application; the bundle does
not enforce it on the transport. ``messenger:insight:doctor`` shows which
transports lack one. See :doc:`Transports and Actions </reference/transports>`.

Transports
----------

``transports.stamp_mode`` sets the stamp policy of all transports,
``transports.overrides`` changes it per transport:

.. code-block:: yaml

    # config/packages/vivace_messenger_insight.yaml
    vivace_messenger_insight:
        transports:
            stamp_mode: native
            overrides:
                # a transport shared with another application
                partner:
                    stamp_mode: interop
                    interop:
                        export_labels: true
                # a transport to an external system: nothing of the bundle crosses it
                reporting:
                    stamp_mode: none
                # regular remove is off by default
                async:
                    allow_remove: true

The names below ``overrides`` must be configured Messenger transports;
scheduler transports are refused, because they serialize nothing. The
``interop`` options of an override inherit the global ones when you leave
them out. ``transports.enabled: false`` switches off the inspection and the
administrative actions, but not the stamp policy.

Retention, Pruning and Exports
------------------------------

.. code-block:: yaml

    # config/packages/vivace_messenger_insight.yaml
    vivace_messenger_insight:
        retention:
            handled: 7d
            failed: 3m
            audit: 2w
        prune:
            max_runtime: 60
        export:
            xlsx_limit: 10000

Every retention is at least one hour, ``retention.orphan_min_age`` at least one
day. :doc:`Retention and Pruning </reference/retention>` explains the rules,
:doc:`The Backend </reference/backend>` the export limits.

The Backend
-----------

.. code-block:: yaml

    # config/packages/vivace_messenger_insight.yaml
    vivace_messenger_insight:
        admin:
            menu_group: Operations
            timezone: Europe/Zurich

``admin.timezone`` must be a time zone identifier known to PHP; without it,
the backend uses the default time zone of PHP. With ``admin: false`` (or
``admin.enabled: false``) no backend service exists; the core and the mapping
are not affected.

Bounds
------

The configuration accepts these values. Where the default is also the
largest allowed value, as for ``limits.*``, ``flow.*``, the batch limits of the
transports and ``scheduler.trigger.max_messages``, you can only lower the
option:

+---------------------------------------------------+--------------------+---------------------------------+
| Option                                            | Default            | Allowed                         |
+===================================================+====================+=================================+
| ``limits.*``                                      | see the reference  | 1 to the default                |
+---------------------------------------------------+--------------------+---------------------------------+
| ``tracking.report_ttl``                           | 300 s              | at least 1                      |
+---------------------------------------------------+--------------------+---------------------------------+
| ``tracking.report_max_bytes``                     | 262144             | 16384 to 262144                 |
+---------------------------------------------------+--------------------+---------------------------------+
| ``journal.retry.max_retries``                     | 1                  | 0 or 1                          |
+---------------------------------------------------+--------------------+---------------------------------+
| ``journal.circuit_breaker.failure_threshold``     | 3                  | 1 to 10                         |
+---------------------------------------------------+--------------------+---------------------------------+
| ``journal.circuit_breaker.cooldown``              | 30 s               | 1 to 300                        |
+---------------------------------------------------+--------------------+---------------------------------+
| ``journal.timeouts.connect`` / ``read`` /         | 2 / 5 / 2 s        | 1 to 10 / 1 to 30 / 1 to 10     |
| ``lock_wait``                                     |                    |                                 |
+---------------------------------------------------+--------------------+---------------------------------+
| ``workers.heartbeat_interval``                    | 15 s               | 1 to 3600                       |
+---------------------------------------------------+--------------------+---------------------------------+
| ``workers.update_interval``                       | 2 s                | 1 to 300                        |
+---------------------------------------------------+--------------------+---------------------------------+
| ``workers.stale_after``                           | 60 s               | 2 to 86400                      |
+---------------------------------------------------+--------------------+---------------------------------+
| ``workers.stalled_after`` / ``idle_ttl`` /        | 1800 / 600 / 86400 | 2 to 604800                     |
| ``busy_ttl``                                      | s                  |                                 |
+---------------------------------------------------+--------------------+---------------------------------+
| ``locking.lease``                                 | 30 s               | 1 to 3600                       |
+---------------------------------------------------+--------------------+---------------------------------+
| ``transports.count_cache_ttl`` /                  | 10 / 5 s           | 0 to 3600                       |
| ``error_cache_ttl``                               |                    |                                 |
+---------------------------------------------------+--------------------+---------------------------------+
| ``transports.list_limit`` / ``max_list_limit``    | 50 / 500           | 1 to 500                        |
+---------------------------------------------------+--------------------+---------------------------------+
| ``transports.retry.batch_limit``                  | 50                 | 1 to 50                         |
+---------------------------------------------------+--------------------+---------------------------------+
| ``transports.remove.batch_limit``                 | 100                | 1 to 100                        |
+---------------------------------------------------+--------------------+---------------------------------+
| ``transports.batch_time_budget``                  | 15 s               | 1 to 15                         |
+---------------------------------------------------+--------------------+---------------------------------+
| ``transports.failure_lookup_limit``               | 500                | 1 to 500                        |
+---------------------------------------------------+--------------------+---------------------------------+
| ``transports.overrides.<name>.operation_timeout`` | none               | more than 0 s                   |
+---------------------------------------------------+--------------------+---------------------------------+
| ``scheduler.trigger.max_messages``                | 100                | 1 to 100                        |
+---------------------------------------------------+--------------------+---------------------------------+
| ``scheduler.pause.cache_ttl``                     | 5 s                | 0 to 300                        |
+---------------------------------------------------+--------------------+---------------------------------+
| ``scheduler.history.list_limit`` / ``next_runs``  | 50 / 5             | 1 to 50 / 1 to 5                |
+---------------------------------------------------+--------------------+---------------------------------+
| ``flow.max_nodes`` / ``max_depth``                | 200 / 30           | 1 to 200 / 1 to 30              |
+---------------------------------------------------+--------------------+---------------------------------+
| ``retention.handled`` / ``retrying`` / ``failed`` | 14d / 30d / 90d /  | at least 1h                     |
| / ``skipped`` / ``audit``                         | 7d / 365d          |                                 |
+---------------------------------------------------+--------------------+---------------------------------+
| ``retention.keep_per_task``                       | 10                 | 1 to 1000                       |
+---------------------------------------------------+--------------------+---------------------------------+
| ``retention.orphan_min_age``                      | 30d                | at least 1d                     |
+---------------------------------------------------+--------------------+---------------------------------+
| ``prune.batch_size`` / ``max_batch_size``         | 5000 / 20000       | 1 to 20000                      |
+---------------------------------------------------+--------------------+---------------------------------+
| ``prune.max_runtime``                             | 120 s              | 1 to 3600                       |
+---------------------------------------------------+--------------------+---------------------------------+
| ``export.csv_limit`` / ``json_limit``             | 100000             | 1 to 1000000                    |
+---------------------------------------------------+--------------------+---------------------------------+
| ``export.xlsx_limit``                             | 25000              | 1 to 100000                     |
+---------------------------------------------------+--------------------+---------------------------------+

Some options depend on each other:

* ``workers``: ``update_interval`` ≤ ``heartbeat_interval`` < ``stale_after``
  ≤ ``idle_ttl`` ≤ ``busy_ttl``, and ``stalled_after`` ≤ ``busy_ttl``;
* ``transports.list_limit`` ≤ ``transports.max_list_limit``;
* ``prune.batch_size`` ≤ ``prune.max_batch_size``;
* ``interop.import_labels`` and ``interop.import_tags`` need
  ``interop.accept_headers`` on the same transport;
* ``tracking.exclude`` accepts only existing classes and interfaces;
* ``scheduler.enabled: true`` needs ``symfony/scheduler`` and an active
  native scheduler.

The size limits are measured on the stored encoding.

Full Configuration Reference
----------------------------

These are all options of the bundle with their default values, as
``bin/console config:dump-reference vivace_messenger_insight`` prints them
(a few comments are shortened or added here):

.. code-block:: yaml

    # config/packages/vivace_messenger_insight.yaml
    vivace_messenger_insight:

        # Capture limits; may only be lowered.
        limits:
            label_length: 500
            max_tags: 10
            tag_length: 64
            payload_bytes: 65536
            handler_result_bytes: 16384
            handler_details_bytes: 131072
            error_message_bytes: 8192
            error_details_bytes: 32768
            stacktrace_frames: 20
            normalization_depth: 3

        # Static kill-switch: false = no tracking and no tracking contexts; the
        # Doctrine mapping and the public stamp classes stay. A static boolean only
        # (no env placeholder); a change needs a container rebuild and a worker restart.
        enabled: true

        # the version of your deployment, recorded with every execution and worker
        application_version: null

        tracking:
            # Worker processing tracked by default.
            async: true

            # Synchronous processing tracked by default; opt-in per message with
            # #[Tracked(sync: true)].
            sync: false

            # Automatic TraceStamp creation; independent of tracking policy, stamp
            # policy and header acceptance.
            auto_trace: true

            # Message classes or interfaces excluded from tracking (lowest priority).
            exclude: []

            # Payload capture default (off).
            capture_payload: false

            # Handler result capture default (off).
            capture_handler_results: false

            # Stack frames without arguments.
            capture_stacktrace: true

            # Indicative memory peak and handler memory deltas.
            capture_memory: true

            # Cache pool of the report channel; must be shared by the receiving
            # process and its executors.
            report_cache_pool: cache.messenger_insight.reports

            # Seconds from the finished report.
            report_ttl: 300

            # Total encoded report size limit incl. metadata and truncation marks;
            # may only be lowered.
            report_max_bytes: 262144

        journal:
            # "auto": own DoctrineBundle connection derived from the connection of
            # the entity manager; or the name of an explicitly configured,
            # independent connection.
            connection: auto

            # Entity manager that maps the three Insight tables.
            entity_manager: default

            retry:
                enabled: true

                # At most one additional insert with the same execution id.
                max_retries: 1

            circuit_breaker:
                enabled: true

                # Consecutive journal failures that open the breaker (1 to 10).
                failure_threshold: 3

                # Seconds without insert attempts (1 to 300).
                cooldown: 30

            # Journal connection time budgets in seconds: connect, network read
            # (pdo_mysql: mysqlnd.net_read_timeout only around the journal connect),
            # InnoDB lock wait. No hard runtime guarantee for every driver operation.
            timeouts:
                # 1 to 10 s.
                connect: 2

                # Per SQL operation, not a total duration of a journal write (1 to 30 s).
                read: 5

                # 1 to 10 s.
                lock_wait: 2

        # Mail label and tag integration.
        mailer:
            enabled: true
            # the subject of the mail in the label
            subject_in_label: true
            # the recipient addresses in the label
            recipient_in_label: false
            # the number of recipients in the label
            recipient_count_in_label: true

        # Worker registry in the cache. Seconds; filesystem pools are single-host only.
        workers:
            enabled: true

            # Shared by every process of every host that consumes (Redis or another
            # shared pool for several hosts).
            cache_pool: cache.messenger_insight.workers

            # Heartbeat write without changes, at native events only.
            heartbeat_interval: 15

            # Throttle of the collected changes.
            update_interval: 2

            # a worker without an observation for this long is shown as stale
            stale_after: 60

            # A known active delivery older than this: possibly hanging.
            stalled_after: 1800

            # lifetime of the registry entry of an idle and of a busy worker
            idle_ttl: 600
            busy_ttl: 86400

        # Symfony Lock for the registry index and the administrative actions.
        # Several hosts need a shared store; FlockStore and SemaphoreStore are
        # single-host only.
        locking:
            # Name of the lock resource of the application (service lock.<store>.factory).
            store: default

            # Installation namespace of all Insight locks; default: the container
            # class, identical on every host of one installation.
            namespace: null

            # Lease of an action lock in seconds. Expiring stores: an action is only
            # allowed when every single step stays below it
            # (transports.overrides.<name>.operation_timeout).
            lease: 30.0

        # Transport stamp policy, transport inspection and administrative actions.
        # Only transports with an effective stamp mode other than "native" are
        # decorated.
        transports:
            # Transport inspection and administrative actions (the stamp policy stays
            # independent of this switch).
            enabled: true

            # Seconds a successful count is reused.
            count_cache_ttl: 10

            # Seconds a failed count is reused.
            error_cache_ttl: 5

            # Default listing limit.
            list_limit: 50

            # Maximum listing limit.
            max_list_limit: 500

            # Global release of the live payload view.
            allow_payload_view: true

            # Regular remove: opt-in only for suitable, verified transports; failure
            # transports need no opt-in.
            allow_remove: false

            # Senders the application explicitly declares as persistent and
            # asynchronous although Insight cannot classify them; the application is
            # responsible for them.
            retry_declared_async_transports: []

            retry:
                # Current routing of the native redispatch.
                routing: current # the only value
                batch_limit: 50

            remove:
                batch_limit: 100

            # Soft time budget of a batch in seconds; a running native operation is
            # not interrupted.
            batch_time_budget: 15

            # Loaded messages per failure transport of a reverse lookup.
            failure_lookup_limit: 500

            # Transports addressing the same physical target. Native Doctrine
            # transports with the same connection, table and queue are detected;
            # other aliases must be declared.
            alias_groups:
                # Prototype: a list of transport names
                - []

            # native: Insight stamps as native stamps; interop: only x-insight-*
            # headers through the native InteropSerializer; none: no Insight stamp
            # and no Insight header, strictly.
            stamp_mode: native # native, interop or none

            interop:
                # Take over x-insight-* observation headers received on this transport
                # (off by default; only for trusted producers).
                accept_headers: false

                # Export the redacted label as x-insight-label.
                export_labels: false

                # Take over x-insight-label as the lowest label source; requires
                # accept_headers.
                import_labels: false

                # Export the redacted tags as x-insight-tags.
                export_tags: false

                # Add suitable x-insight-tags after the local tags; reserved technical
                # tags are never imported; requires accept_headers.
                import_tags: false

                # Export x-insight-schedule-run-id as external correlation information
                # (run id only, never imported).
                export_schedule_run_id: false

            # Per configured Messenger transport (by name).
            overrides:
                # Prototype: the name of a Messenger transport
                name:
                    # Automatic trace continuation for messages received on this
                    # transport; null inherits tracking.auto_trace.
                    auto_trace: null

                    stamp_mode: null # native, interop, none or null (inherit)

                    # the same options as transports.interop; null inherits them
                    interop:
                        accept_headers: null
                        export_labels: null
                        import_labels: null
                        export_tags: null
                        import_tags: null
                        export_schedule_run_id: null

                    # Regular remove opt-in of this transport; null inherits
                    # transports.allow_remove.
                    allow_remove: null

                    # Seconds within which every native operation of this transport
                    # reliably ends, declared by the application; required for actions
                    # with an expiring lock store.
                    operation_timeout: null

        # Integration of the native Symfony Scheduler (optional package
        # symfony/scheduler).
        scheduler:
            # auto: only with an available and active native scheduler; true without
            # one is a configuration error; false disables only the Insight
            # integration (the native scheduler stays unchanged).
            enabled: auto # auto, true or false

            # Manual task trigger (asynchronous dispatch of the generated messages).
            trigger:
                enabled: true

                # Fallback transport for tasks without explicit task transports and
                # without asynchronous routing; null refuses such tasks.
                default_transport: async

                # Allows naming a target transport per trigger, limited to
                # allowed_transports.
                allow_transport_override: false
                allowed_transports: []

                # "<schedule>" or "<schedule>:<task id>" excluded from manual
                # triggers, e.g. tasks that depend on native scheduler events,
                # callbacks or checkpoints.
                excluded_tasks: []

                # Maximum generated messages per trigger; more are detected before
                # the first send and nothing is sent.
                max_messages: 100

                # Explicit release of manual triggers for callback and own message
                # providers (their message generation runs application code).
                allow_dynamic_providers: false

            pause:
                # Seconds a process reuses the read pause state; no immediate global
                # effect.
                cache_ttl: 5

                # On a pause store failure the last known state applies, including
                # expiry.
                failure_strategy: last_known # the only value

                # Without a known state: allow (fail-open) or deny (fail-closed).
                initial_failure_strategy: allow # allow or deny

            history:
                # Observed runs per list.
                list_limit: 50

                # Next regular run dates per task.
                next_runs: 5

        # FlowResolver limits; may only be lowered.
        flow:
            max_nodes: 200
            max_depth: 30

        # Retention enforced by messenger:insight:prune per execution outcome and for
        # the audit (durations: 15s, 5min, 2h, 14d, 2w, 3m; a month is 30 days; at
        # least one hour).
        retention:
            handled: 14d
            retrying: 30d
            failed: 90d
            skipped: 7d
            audit: 365d

            # Newest observed runs per scheduler task that are kept with all their
            # executions.
            keep_per_task: 10

            # Minimum age of the last observed run before an explicit orphan cleanup
            # may delete the history of a removed task.
            orphan_min_age: 30d

        # Batches and soft time budget of messenger:insight:prune.
        prune:
            # Executions or audit entries per batch; a batch is deleted in statements
            # of at most 1000 ids.
            batch_size: 5000

            # Largest batch size accepted by --batch-size.
            max_batch_size: 20000

            # Soft time budget in seconds: the running batch is completed, then the
            # run ends; the next run continues.
            max_runtime: 120

        # Row limits of the backend exports; a larger result is refused or exported
        # only as an explicitly confirmed, marked limited export.
        export:
            csv_limit: 100000
            json_limit: 100000
            xlsx_limit: 25000

        # Backend in the Vivace admin; disabling it never affects the core or the mapping.
        admin:
            enabled: true

            # Label of the menu group in the sidebar of the Vivace admin.
            menu_group: Messenger

            # Prepend the collective role ROLE_MESSENGER_INSIGHT_ADMIN with every
            # backend role to the role hierarchy.
            role_hierarchy: true

            # Time zone of the backend (dates, calendar windows, statistics buckets);
            # null: the PHP default time zone.
            timezone: null

The following chapters explain the options in detail:

* ``enabled``, ``tracking``, ``journal``, ``mailer`` and ``limits``:
  :doc:`Tracking </reference/tracking>`
* ``transports`` and ``locking``:
  :doc:`Transports and Actions </reference/transports>`
* ``admin``, ``export``, ``flow`` and ``workers``:
  :doc:`The Backend </reference/backend>`
* ``scheduler``: :doc:`Scheduler Integration </reference/scheduler>`
* ``retention`` and ``prune``:
  :doc:`Retention and Pruning </reference/retention>`
* capture, redaction and the roles:
  :doc:`Security and Privacy </reference/security>`
