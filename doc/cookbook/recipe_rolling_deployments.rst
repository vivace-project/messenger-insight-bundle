Rolling Deployments
===================

During a rolling deployment, the old and the new version of your application
run side by side for a while. Old workers consume messages that new web
servers dispatched, new workers consume messages that are still waiting from
the old version, and a retry can bring a message back to either of them.
Every message carries the stamps of Messenger Insight, so both versions must
be able to read the stamps of the other.

The Compatibility Rule
----------------------

The stamps that travel with your messages follow a fixed rule from one
version of the bundle to the next:

* Their class names and their fields stay. A field is never removed, renamed
  or given another type; a new field always has a default.
* A newer version ignores fields it does not know and gives missing optional
  fields their default.
* Invalid values are ignored by the tracking, never trusted.

What this means depends on the serializer of the transport:

PHP serializer (the Messenger default)
    Every stamp has an explicit serialized form with defaults, so the rule
    also holds for missing or damaged fields.
Symfony serializer
    Messenger rebuilds each stamp from its ``X-Message-Stamp-*`` header
    through its constructor. Unknown fields are ignored and missing optional
    fields get their default. A header with a missing required field or a
    wrong type makes the whole message undecodable; compatible versions never
    write such headers, and on ``native`` transports these headers come only
    from your own application.
``interop`` transports
    Only the ``x-insight-*`` headers of contract version 1 cross the
    transport; unknown headers are ignored.
``none`` transports
    No data of the bundle crosses the transport at all.

The rule covers the way forward. Messages that an older version serialized
stay processable by a newer one; going back to an older version is not
covered. Before you downgrade the bundle, let your transports drain.

Deploying a New Version
-----------------------

#. Review the migration of the journal that the new version needs, if any,
   and run it before the new workers start. Create indexes on large tables
   with online DDL, so that the old workers can keep writing.
#. Build or warm up the container as part of the deployment.
#. Restart every worker. A worker keeps the container it started with: a new
   version of the bundle, and every change of its configuration, takes effect
   in a worker only after its restart. This includes the kill switch.
#. Run the doctor on the new version.

Comparing the Versions
----------------------

Record the deployed version with every execution. Set
``application_version``, for example from an environment variable that your
deployment sets:

.. code-block:: yaml

    # config/packages/vivace_messenger_insight.yaml
    vivace_messenger_insight:
        application_version: '%env(APP_VERSION)%'

During and after the rollout, the backend shows which version ran each
execution. Filter the execution list by the deployment to see the failures of
the new version only, or group the statistics by deployment to compare the
failure rates and run times of the old and the new version side by side.
``messenger:insight:prune --application-version=<version>`` removes the
executions of one version, for example of a test rollout.

Caveats
-------

* Changing the stamp policy of a transport between ``native`` and ``none``
  is safe in both directions: a ``none`` transport removes the stamps of the
  bundle from every message it receives, and a message without them starts a
  new trace.
* Switching a transport to ``interop`` usually also switches its serializer
  to the ``InteropSerializer``. Like any change of a serializer, this changes
  the format of the messages on the transport: drain the transport first.
* Old and new processes must share the lock namespace of the bundle, so that
  their administrative actions exclude each other. By default, it is the
  class name of the compiled container; set ``locking.namespace`` to a fixed
  value of your own if you want it independent of the container.
