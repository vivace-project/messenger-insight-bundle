Installation
============

This chapter sets up Messenger Insight in your application. At its end, your
workers record every handler execution in the journal, and you see them in
the backend in your Vivace admin. The :doc:`next chapter </getting_started/first_steps>`
takes a tour of what you can do with them.

You need PHP 8.4.1 or higher, Symfony 8.2 or higher with ``symfony/messenger``
8.2.1 or higher, Doctrine DBAL 4.3, Doctrine ORM 3.8 and DoctrineBundle 3.1 or
higher, and MySQL 8.4 LTS or MariaDB 10.11 or higher for the journal. SQLite
works for tests only; PostgreSQL is not supported. The backend is optional:
it needs the Vivace admin 1.0 or higher (``vivace-project/admin-orm-bundle``)
and ``vivace-project/adminlte-theme-bundle``.

Installing the Package
----------------------

Install the bundle with Composer:

.. code-block:: terminal

    $ composer require vivace-project/messenger-insight-bundle

If Symfony Flex does not register the bundle, add it to
``config/bundles.php``::

    // config/bundles.php
    return [
        // ...
        Vivace\MessengerInsightBundle\VivaceMessengerInsightBundle::class => ['all' => true],
    ];

The bundle configures itself: it registers its Doctrine mapping, its
Messenger middleware and listeners, its services, the menu of the backend, a
collective role in the role hierarchy and the header mapper of its
``interop`` transports. It never runs a migration, never enables native
identity stamps, installs no cron job, and changes no serializer of a
``native`` transport, no user group, no native scheduler configuration and no
table of a native inbox, outbox or transport.

Configuring the Bundle
----------------------

Create the configuration file of the bundle. All options have safe defaults:
the capture of payloads and handler results is off, and no transport accepts
headers of other applications. This file only makes the two most important
options visible:

.. code-block:: yaml

    # config/packages/vivace_messenger_insight.yaml
    vivace_messenger_insight:
        # the static kill switch: false records nothing (rebuild the container
        # and restart the workers after a change)
        enabled: true

        # the deployed version, recorded with every execution (optional)
        # application_version: '%env(default::APP_VERSION)%'

        journal:
            # an own connection, derived from the connection of the entity manager
            connection: auto

``application_version`` is free text, for example a release tag or a commit
hash; the backend and the statistics filter and group by it. The
:doc:`configuration reference </reference/configuration>` lists all options,
and this command prints them with their defaults:

.. code-block:: terminal

    $ php bin/console config:dump-reference vivace_messenger_insight

Native identities are optional. When you enable
``framework.messenger.identity_stamps``, every execution also records the
native message, correlation and causation ids, and the backend shows how
messages caused each other. The bundle uses these ids but never enables them
for you.

The Journal Connection and Its Migration
----------------------------------------

The journal consists of exactly three tables: ``messenger_execution``,
``messenger_schedule_pause`` and ``messenger_audit``. The bundle writes them
on a connection of its own, so that a journal write never joins, waits for or
rolls back with one of your business transactions.

With ``journal.connection: auto`` (the default), the bundle derives the
connection ``messenger_insight_journal`` from the connection of the entity
manager ``journal.entity_manager`` (``default``). The derived connection has
the same driver, credentials, server version and driver options, but no
logging, no profiling, no persistent connection, no replicas, no wrapper
class, and auto-commit on. Your own connections stay unchanged. If your
application already has a connection named ``messenger_insight_journal``,
the container build fails: configure the journal connection explicitly
instead.

An explicit connection must be dedicated to the journal. The container build
refuses it when it is the default connection or the connection of an entity
manager, when it is persistent, disables auto-commit or uses read replicas.
The bundle uses it exactly as configured, so switch off logging and
profiling yourself; otherwise Doctrine may record SQL parameters with journal
data in your logs or in the profiler:

.. code-block:: yaml

    # config/packages/doctrine.yaml
    doctrine:
        dbal:
            default_connection: default
            connections:
                default:
                    url: '%env(resolve:DATABASE_URL)%'
                insight_journal:
                    url: '%env(resolve:DATABASE_URL)%'
                    logging: false
                    profiling: false

.. code-block:: yaml

    # config/packages/vivace_messenger_insight.yaml
    vivace_messenger_insight:
        journal:
            connection: insight_journal

The three tables are mapped in the entity manager ``journal.entity_manager``.
Generate a migration for this entity manager and run it:

.. code-block:: terminal

    $ php bin/console doctrine:migrations:diff
    $ php bin/console doctrine:migrations:migrate

Check the generated migration before you run it. On MySQL and MariaDB it must
contain:

* ``DATETIME(3)`` for the time columns, which store milliseconds;
* the collations of the columns: ``utf8mb4_bin`` for identifiers and tags,
  ``utf8mb4_unicode_ci`` for readable texts;
* all indexes of the mapping, including the statistics index
  ``idx_mi_execution_stats``.

When you add indexes to a large existing journal, create them with online DDL.
The doctor compares the physical tables with the mapping (its checks
``journal.schema`` and ``journal.indexes``) and changes nothing.

Cache and Lock
--------------

The bundle keeps its runtime data in Symfony Cache pools and coordinates its
processes with Symfony Lock. On a single host, the defaults work:

+-------------------------------------+----------------------------------------+---------------------------------+
| Purpose                             | Default                                | Several hosts                   |
+=====================================+========================================+=================================+
| Report channel of                   | ``cache.messenger_insight.reports``, a | a pool that every worker and    |
| ``messenger:consume --concurrency`` | filesystem pool                        | its executors reach, for        |
| (``tracking.report_cache_pool``)    |                                        | example Redis                   |
+-------------------------------------+----------------------------------------+---------------------------------+
| Worker registry                     | ``cache.messenger_insight.workers``,   | a shared pool, with the same    |
| (``workers.cache_pool``)            | based on ``cache.app``                 | ``framework.cache.prefix_seed`` |
|                                     |                                        | on every host                   |
+-------------------------------------+----------------------------------------+---------------------------------+
| Statistics snapshots                | ``cache.messenger_insight.snapshots``, | a shared pool                   |
|                                     | based on ``cache.app``                 |                                 |
+-------------------------------------+----------------------------------------+---------------------------------+
| Locks (``locking.store``)           | the lock resource ``default`` of the   | a shared store; ``FlockStore``  |
|                                     | framework                              | and ``SemaphoreStore`` lock on  |
|                                     |                                        | one host only                   |
+-------------------------------------+----------------------------------------+---------------------------------+

Retry, remove, pause, resume, trigger and prune need a usable lock store. With an expiring store, such as Redis or a
database, every transport involved in a retry or remove needs a declared
``transports.overrides.<name>.operation_timeout`` below ``locking.lease``;
otherwise these actions stay disabled, and the doctor tells you why. The
:doc:`Several Hosts </cookbook/recipe_multiple_hosts>` recipe shows a
complete setup.

The Backend
-----------

The backend lives in your Vivace admin. If your application has none yet,
install the admin with its theme:

.. code-block:: terminal

    $ composer require vivace-project/admin-orm-bundle vivace-project/adminlte-theme-bundle

Register the bundles of the Vivace admin: SecurityBundle, TwigBundle,
StimulusBundle, KnpMenuBundle, VivaceTwigBundle, VivaceFormBundle,
VivaceBlockBundle, VivaceExporterBundle, VivaceAdminBundle,
VivaceAdminORMBundle and VivaceAdminlteThemeBundle. Without
``StimulusBundle``, every page of the backend fails with HTTP 500; the doctor
(see `Checking the Installation`_) reports it. Then install the public assets
of the bundle:

.. code-block:: terminal

    $ php bin/console assets:install

Loading the Routes
~~~~~~~~~~~~~~~~~~

The backend has two kinds of routes. The two admins (executions and audit)
are admins of the Vivace admin, and their routes come with its route loader
that your application already imports. The other pages, their live fragments
and the actions come from the route loader of the bundle. Import it with the
same prefix as your admin:

.. code-block:: yaml

    # config/routes/vivace_messenger_insight.yaml
    vivace_messenger_insight:
        resource: .
        type: vivace_messenger_insight
        prefix: /admin

As with the route loader of the Vivace admin, the resource ``.`` is only there
because Symfony requires a resource for every import. With
``admin.enabled: false``, with the kill switch or without the Vivace admin,
the import stays valid and yields no route.

Assigning the Roles
~~~~~~~~~~~~~~~~~~~

Every page, fragment, block, action and export checks its own role on the
server. ``ROLE_MESSENGER_INSIGHT_VIEW`` shows the dashboard, the transports,
the workers, the schedules and the statistics; further roles grant the
execution list, details, payloads, exports, deletion, the audit and every
administrative action. The collective role ``ROLE_MESSENGER_INSIGHT_ADMIN``
contains all of them; the bundle adds it to your role hierarchy unless you set
``admin.role_hierarchy: false``.

Give the roles to your user groups in the role hierarchy, for example:

.. code-block:: yaml

    # config/packages/security.yaml
    security:
        # ...
        role_hierarchy:
            ROLE_ADMIN: [ROLE_MESSENGER_INSIGHT_ADMIN]
            ROLE_SUPPORT:
                - ROLE_MESSENGER_INSIGHT_VIEW
                - ROLE_MESSENGER_INSIGHT_ADMIN_EXECUTION_LIST
                - ROLE_MESSENGER_INSIGHT_ADMIN_EXECUTION_VIEW

The admins of the bundle check these roles themselves, whatever security
handler your Vivace admin uses. Protect the URLs of your admin with your
firewall and access control as usual.
:doc:`The Backend </reference/backend>` lists every role and shows how to add
the dashboard blocks of the bundle to the dashboard of your admin.

Optional Integrations
---------------------

Scheduler
~~~~~~~~~

With ``symfony/scheduler`` installed and the native scheduler active, the
scheduler integration starts by itself (``scheduler.enabled: auto``): run
history, pause and resume, and manual triggers. Cron triggers of the native
scheduler need ``dragonmantank/cron-expression``. If you configure scheduler
transports yourself, use a literal ``schedule://<name>`` DSN: a DSN that is
resolved only at runtime, such as ``%env(...)%``, is not recognized, and the
pause and the run history do not work for that schedule. See
:doc:`Scheduler Integration </reference/scheduler>`.

XLSX Exports
~~~~~~~~~~~~

The execution list of the backend exports CSV and JSON. For XLSX, install
``openspout/openspout`` 5; it needs the PHP extension ``zip``:

.. code-block:: terminal

    $ composer require openspout/openspout:^5.0

Mail Labels
~~~~~~~~~~~

When ``symfony/mailer`` sends mails through Messenger, the executions of
``SendEmailMessage`` get the subject and the number of recipients as label and
the tag ``mail``. The mail itself is never stored. The ``mailer`` options of
the :doc:`configuration </reference/configuration>` control what the label
contains.

Retention
---------

The journal grows until ``messenger:insight:prune`` deletes old executions
and audit entries. The bundle has no background job: run the command daily
from an external cron job, for example:

.. code-block:: text

    15 3 * * * cd /srv/app && php bin/console messenger:insight:prune --no-interaction --batch-size=5000 --max-runtime=120

The defaults keep ``handled`` executions for 14 days, ``retrying`` ones for
30 days, ``failed`` ones for 90 days, ``skipped`` ones for 7 days and audit
entries for 365 days. A run that ends because of its time budget is
successful (exit code ``0``); the next run continues. On a large existing
journal, start with ``--dry-run`` and a short ``--max-runtime``. See
:doc:`Retention and Pruning </reference/retention>`.

Checking the Installation
-------------------------

Run the doctor:

.. code-block:: terminal

    $ php bin/console messenger:insight:doctor

It checks the platform, the bundles, the journal, the tracking, the cache
pools, the lock store, the transports, the serializers, the scheduler and the
operation, without side effects. Every check ends with ``PASS``, ``WARN``,
``FAIL`` or ``SKIP``; the command exits with ``1`` when a check fails.
``--format=json`` prints a machine-readable report, ``--strict`` lets
warnings fail as well, and ``-v`` shows the details of each check. Run the
doctor after every deployment.

Then clear the cache, restart your workers and look at the first figures:

.. code-block:: terminal

    $ php bin/console cache:clear
    $ php bin/console messenger:insight --once

The Kill Switch
---------------

``enabled: false`` switches the bundle off: nothing is tracked or written,
and only the doctor remains. The switch is static: environment placeholders
are refused, and a change needs a rebuilt container and restarted workers.
The Doctrine mapping, the stamp classes and the privacy boundaries of the
transports stay. The :doc:`kill switch recipe </cookbook/recipe_kill_switch>`
explains the details and the partial switches.

Upgrading
---------

To upgrade the bundle:

#. Update the package with Composer.
#. Generate the migration of the journal, review it and run it. Create
   indexes on large tables with online DDL.
#. Clear or warm up the cache, as part of your deployment.
#. Restart every worker: a worker keeps the container it started with.
#. Run the doctor.

Messages that an older version serialized stay processable by the newer one.
Before you go back to an older version, let the transports drain. The
:doc:`Rolling Deployments </cookbook/recipe_rolling_deployments>` recipe
explains what holds while old and new workers run side by side.

Removing the Bundle
-------------------

#. Set ``enabled: false``, deploy and restart every worker.
#. Let your transports, including the failure transports, drain of the
   messages that were sent while the bundle was active: they carry stamps of
   the bundle, and without its classes your workers cannot decode them.
#. Remove the package, its configuration, the route import and the entry in
   ``config/bundles.php``.
#. Drop the three tables with a migration if you no longer need their data.
