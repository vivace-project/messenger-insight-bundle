VivaceMessengerInsightBundle
============================

VivaceMessengerInsightBundle makes the work of `Symfony Messenger`_ visible.
It records every execution of a message handler in a journal of your
database: which message ran, on which transport and worker, how long it
waited and ran, whether it succeeded, was retried or failed, and how retries
and nested messages belong together. An optional backend in your Vivace admin lists and
filters the executions, shows their details and traces, summarizes them in
statistics and exports them. It also shows your transports, failure
transports, workers and schedules, and lets authorized users retry or remove
failed messages, pause schedules and trigger them by hand.

The bundle plugs into Messenger only through its public extension points:
middleware, events, stamps, receivers and schedule providers. It never
replaces the worker, the scheduler or the serializers of your application,
and it never blocks your message processing: when the journal is not
available, your handlers run as before.

Table of Contents
-----------------

Getting Started
~~~~~~~~~~~~~~~

* :doc:`Installation </getting_started/installation>` (the package, the
  journal connection and its migration, cache and lock, the backend and its
  roles, retention, checking the installation)
* :doc:`First Steps </getting_started/first_steps>` (what is recorded, labels
  and tags, a tour of the backend, the doctor)

Reference
~~~~~~~~~

* :doc:`Architecture </reference/architecture>` (how the parts work
  together: tracking, the journal, the report channel of parallel workers,
  stamps and transport policies, read and action services, statistics
  snapshots, the scheduler integration)
* :doc:`Configuration </reference/configuration>` (the full configuration
  reference and its bounds)
* :doc:`Tracking </reference/tracking>` (what is recorded, labels and tags,
  capture and privacy, the report channel, inbox and outbox, the kill switch)
* :doc:`Transports and Actions </reference/transports>` (stamp policies per
  transport, the interop header contract, redaction, inspection, retry and
  remove)
* :doc:`The Backend </reference/backend>` (pages, filters, statistics,
  exports, roles, dashboard blocks)
* :doc:`Scheduler Integration </reference/scheduler>` (run history, pause,
  manual trigger, limits)
* :doc:`Retention and Pruning </reference/retention>` (retention per outcome,
  the prune command, keep-per-task, orphans)
* :doc:`Console Commands </reference/console>` (the live view, the doctor,
  the scheduler commands, pruning)
* :doc:`Security and Privacy </reference/security>` (roles and rights, payload
  access, redaction, audit of administrative actions, trust boundaries)
* :doc:`Developer API </reference/public_api>` (extension points, read and
  action services, events, rolling deployments)
* :doc:`Limitations and Operation </reference/limitations>` (compatibility,
  known limits, parallel workers, performance, operation)
* :doc:`Out of Scope </reference/out_of_scope>` (what the bundle deliberately
  does not do)

Cookbook
~~~~~~~~

* :doc:`Several Hosts </cookbook/recipe_multiple_hosts>` (shared cache pools
  and lock store, operation timeouts)
* :doc:`Exchanging Messages with Another Application </cookbook/recipe_interop>`
  (the ``interop`` policy, accepting headers, signing)
* :doc:`Rolling Deployments </cookbook/recipe_rolling_deployments>` (old and
  new workers on the same transports)
* :doc:`Switching the Bundle Off </cookbook/recipe_kill_switch>` (the kill
  switch, partial switches, removing the bundle)
* :doc:`Journal Performance on MySQL and MariaDB </cookbook/recipe_database_performance>`
  (durability, binary log, indexes, what tracking costs)
* :doc:`Labels and Tags </cookbook/recipe_labels_and_tags>` (attributes,
  stamps, label strategies, searching by tag)

Technical Requirements
----------------------

VivaceMessengerInsightBundle requires the following:

* PHP 8.4.1 or higher;
* Symfony 8.2 or higher, with ``symfony/messenger`` 8.2.1 or higher;
* Doctrine DBAL 4.3, Doctrine ORM 3.8 and DoctrineBundle 3.1 or higher;
* MySQL 8.4 LTS or MariaDB 10.11 or higher for the journal;
* for the optional backend: the Vivace admin 1.0 or higher
  (``vivace-project/admin-orm-bundle``) and
  ``vivace-project/adminlte-theme-bundle``.

Optional: ``symfony/scheduler`` for the scheduler integration,
``openspout/openspout`` 5 with the PHP extension ``zip`` for XLSX exports.

Installation
------------

.. code-block:: terminal

    $ composer require vivace-project/messenger-insight-bundle

Then follow :doc:`Installation </getting_started/installation>`: the bundle
needs a journal connection, a migration of its three tables, a cache and a
lock store, and the routes and roles of the backend.

.. _`Symfony Messenger`: https://symfony.com/doc/current/messenger.html
