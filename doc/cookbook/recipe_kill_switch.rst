Switching the Bundle Off
========================

Messenger Insight is built to stay out of the way: a journal that does not
answer delays a write only by the time budgets of the journal connection,
after three failures in a row the circuit breaker stops trying for a while,
and every error of the bundle is caught before it reaches your handlers.
Still, there are situations in which you want it off: while you investigate a
problem, when a part of it does not fit your infrastructure, or before you
remove it. This recipe shows the kill switch, the partial switches, and the
removal of the bundle.

The Kill Switch
---------------

Set ``enabled`` to ``false``:

.. code-block:: yaml

    # config/packages/vivace_messenger_insight.yaml
    vivace_messenger_insight:
        enabled: false

The switch is static. The bundle decides at container build which services
exist, so an environment variable could not switch them at runtime;
placeholders such as ``%env(bool:INSIGHT_ENABLED)%`` are refused with a clear
message instead of being ignored. A change takes effect in three steps:

#. Change the configuration and deploy it.
#. Rebuild the container, with ``cache:clear`` or the cache warm-up of your
   deployment.
#. Restart every worker, for example with ``messenger:stop-workers`` and your
   process manager. A worker keeps the container it started with; until its
   restart, it records as before.

What Stops and What Stays
~~~~~~~~~~~~~~~~~~~~~~~~~

With the kill switch, these parts stop:

* the tracking: no execution is recorded and nothing is written to the
  journal;
* the worker monitoring and the worker registry;
* the scheduler integration: no run ids, no manual triggers, and stored
  pauses are no longer enforced, so paused tasks run again;
* the transport inspection and the administrative actions;
* the export and the import of ``x-insight-*`` headers;
* the backend: the route import yields no route, and the menu group
  disappears;
* the console commands, except ``messenger:insight:doctor``, which reports
  the kill switch.

These parts stay on purpose:

* The Doctrine mapping and the DBAL types of the bundle. The migration diffs
  of your application keep the three tables, and their data stays.
* The stamp classes. Messages that are still in your transports carry stamps
  of the bundle and stay decodable; they are simply not tracked.
* The privacy boundaries of the transports: a ``none`` transport still lets
  no Insight data pass, an ``interop`` transport still removes Insight stamp
  headers, and local stamps are never sent.

.. note::

    ``LabelStamp`` and ``TagsStamp`` that your code adds to a dispatch travel
    unchanged over ``native`` transports while the bundle is switched off.
    With the bundle on, they are redacted and validated before every send;
    with the kill switch, nothing touches them.

Partial Switches
----------------

Often you only want to switch off a part. All these options are static as
well: rebuild the container and restart the workers after a change.

+---------------------------------------------+---------------------------------------------------------+
| Option                                      | Effect                                                  |
+=============================================+=========================================================+
| ``tracking.async: false``                   | Worker processing is no longer recorded by default.     |
|                                             | Message classes with ``#[Tracked]`` are still recorded. |
+---------------------------------------------+---------------------------------------------------------+
| ``#[Untracked]``, ``UntrackedStamp``,       | Single message classes, interfaces or dispatches are    |
| ``tracking.exclude``                        | not recorded.                                           |
|                                             | ``#[Untracked(onlyWithoutHandler: true)]`` excludes a   |
|                                             | class only when Messenger found no handler for it.      |
+---------------------------------------------+---------------------------------------------------------+
| ``tracking.capture_payload: false``,        | No payloads and no handler results are stored (the      |
| ``tracking.capture_handler_results: false`` | default).                                               |
+---------------------------------------------+---------------------------------------------------------+
| ``workers.enabled: false``                  | No worker monitoring and no worker registry; the worker |
|                                             | page and block disappear.                               |
+---------------------------------------------+---------------------------------------------------------+
| ``transports.enabled: false``               | No transport inspection, no retry and remove, and no    |
|                                             | manual scheduler triggers. The stamp policies of the    |
|                                             | transports stay active.                                 |
+---------------------------------------------+---------------------------------------------------------+
| ``scheduler.enabled: false``                | The scheduler integration of the bundle is off: no run  |
|                                             | ids, no pauses, no triggers. Your native scheduler runs |
|                                             | unchanged, and stored pauses are no longer enforced.    |
+---------------------------------------------+---------------------------------------------------------+
| ``scheduler.trigger.enabled: false``        | Only the manual triggers are off.                       |
+---------------------------------------------+---------------------------------------------------------+
| ``admin.enabled: false``                    | No backend. Tracking, the journal and the console       |
|                                             | commands keep working.                                  |
+---------------------------------------------+---------------------------------------------------------+
| ``mailer.enabled: false``                   | Mails sent through Messenger get no label and no        |
|                                             | ``mail`` tag from the bundle.                           |
+---------------------------------------------+---------------------------------------------------------+

You rarely need a switch because of a journal outage. The journal writes are
bounded by time budgets (``journal.timeouts``), and the circuit breaker
(``journal.circuit_breaker``) stops trying for 30 seconds after three
failures in a row. Keep the breaker enabled.

Removing the Bundle
-------------------

To remove Messenger Insight from an application:

#. Switch it off with ``enabled: false``, deploy, and restart every worker.
   From now on, no new message gets stamps of the bundle.
#. Let your transports drain, including the failure transports. Messages that
   were sent while the bundle was active carry its stamps, and without the
   stamp classes your workers cannot decode them. Retry or remove what is
   left in the failure transports.
#. Remove the package:

   .. code-block:: terminal

       $ composer remove vivace-project/messenger-insight-bundle

   Remove the configuration file, the route import and the entry in
   ``config/bundles.php``, and the roles ``ROLE_MESSENGER_INSIGHT_*`` from
   your role hierarchy.
#. If you no longer need the data, generate a migration that drops
   ``messenger_execution``, ``messenger_schedule_pause`` and
   ``messenger_audit``, review it and run it. Keep an export of the audit
   entries if your organization needs them.

See :doc:`Installation </getting_started/installation>` for the other side of
these steps, and :doc:`Configuration </reference/configuration>` for all
options.
