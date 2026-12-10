Exchanging Messages with Another Application
============================================

Messenger Insight keeps its data in stamps: the trace, the attempt, the queue
time, the label and the tags travel with each message. Between the workers of
your own application this is what you want. On a transport that you share
with another application, it is not:

* The other application cannot decode stamp classes it does not know, for
  example a service in another language or a Symfony application without
  this bundle.
* The stamps carry internal data of your application, such as labels and
  tags, to a system you may trust less.
* In the other direction, a producer that you do not control could send
  stamps or headers that look like Insight data.

The solution is a stamp policy per transport. ``transports.stamp_mode`` sets
the default, ``transports.overrides.<name>.stamp_mode`` the policy of one
transport. Besides the default ``native``, there are two policies for shared
transports:

``none``
    No Insight stamp and no Insight header crosses the transport, in either
    direction. It works with any serializer.
``interop``
    Insight data crosses the transport only as ``x-insight-*`` headers of the
    native ``InteropSerializer``, and you decide per direction what is sent
    and what is accepted.

Sending Nothing: ``none``
-------------------------

Use ``none`` when the other side should not see anything of the bundle, for
example a transport to an external system:

.. code-block:: yaml

    # config/packages/vivace_messenger_insight.yaml
    vivace_messenger_insight:
        transports:
            overrides:
                webhooks:
                    stamp_mode: none

The policy holds for every way a message takes over this transport: the
first send, automatic and manual retries, the failure forwarding, an outbox
relay and a redispatch. The bundle removes its own stamps and headers and
leaves native stamps and stamps of other libraries untouched.

If most of your transports are shared, make ``none`` the default and allow
``native`` only for your internal transports:

.. code-block:: yaml

    # config/packages/vivace_messenger_insight.yaml
    vivace_messenger_insight:
        transports:
            stamp_mode: none
            overrides:
                async:
                    stamp_mode: native
                failed:
                    stamp_mode: native

Sending Headers: ``interop``
----------------------------

Use ``interop`` when the other side should be able to follow your messages,
for example to continue your trace. The transport must use the native
``InteropSerializer``:

.. code-block:: yaml

    # config/packages/messenger.yaml
    framework:
        messenger:
            transports:
                partner_orders:
                    dsn: '%env(PARTNER_ORDERS_DSN)%'
                    serializer: messenger.transport.interop_serializer

.. code-block:: yaml

    # config/packages/vivace_messenger_insight.yaml
    vivace_messenger_insight:
        transports:
            overrides:
                partner_orders:
                    stamp_mode: interop
                    interop:
                        export_labels: true
                        export_tags: true

While tracking is active, every message on this transport carries the
technical headers of the contract, version 1:

=============================  ================================================
Header                         Content
=============================  ================================================
``x-insight-trace-id``         The trace id, a UUID.
``x-insight-attempt``          The attempt, from 1 to 999999999.
``x-insight-dispatched-at``    The original dispatch, in Unix milliseconds.
``x-insight-queued-at``        The send to the transport, in Unix
                               milliseconds.
=============================  ================================================

The optional headers are off by default and switched on per direction:

* ``export_labels`` sends the redacted label as ``x-insight-label`` (at most
  500 characters and 2000 bytes).
* ``export_tags`` sends the redacted tags as ``x-insight-tags``, a JSON array
  of at most ten tags of 64 characters and 1024 bytes in total.
* ``export_schedule_run_id`` sends the run id of a scheduler run as
  ``x-insight-schedule-run-id``, without schedule or task names. It is never
  imported.

Payloads, handler results, errors, policies and local data never cross a
transport. The bundle builds its own copy of your ``InteropSerializer`` for
each such transport and adds its header mapper only there; your own header
mappers stay as they are.

Accepting Headers
-----------------

On a transport that receives messages from another application, the
``x-insight-*`` headers are ignored by default, and every delivery starts a
trace of its own. To continue the trace of the producer, accept its headers:

.. code-block:: yaml

    # config/packages/vivace_messenger_insight.yaml
    vivace_messenger_insight:
        transports:
            overrides:
                partner_events:
                    stamp_mode: interop
                    interop:
                        accept_headers: true
                        import_labels: true
                        import_tags: true

``accept_headers`` takes over the trace id, the attempt and the times.
``import_labels`` and ``import_tags`` need ``accept_headers`` on the same
transport; the container build fails otherwise. An imported label is the
lowest label source: every label of your own wins over it. Imported tags come
after your own tags, and reserved tags such as ``schedule`` or
``retry:manual`` are never imported.

Accepted headers are observation data, not authenticated facts. Invalid,
oversized, contradictory or unknown headers are ignored and counted, never
turned into an error. A header never switches tracking or capture on or off,
and it never authorizes anything.

Whatever you accept, the bundle removes the stamp headers of its own stamp
classes from every incoming message of an ``interop`` transport before
Messenger decodes it. A producer cannot inject Insight stamps through this
transport, only the ``x-insight-*`` headers you accept.

Trust and Signing
-----------------

Accept headers only from producers you trust, and keep producers of
different trust on separate transports. The doctor warns when your
``interop`` transports accept headers differently.

The bundle adds no authentication of its own. When you need to know that a
message really comes from the expected producer, use the native signing of
Messenger on the transport:

.. code-block:: yaml

    # config/packages/messenger.yaml
    framework:
        messenger:
            transports:
                partner_events:
                    dsn: '%env(PARTNER_EVENTS_DSN)%'
                    serializer: messenger.transport.interop_serializer
                    sign: true

Messenger then signs every message it sends to this transport and refuses
unsigned messages it receives from it; the failure transport and the outbox of
a signing transport must sign as well. The policies of the bundle work inside
the native signing: Insight data is removed before a message is signed, and
the signature is verified on the unchanged message before the policy filters
anything. Signing is not required by the bundle.

Caveats
-------

* ``interop`` requires the native ``InteropSerializer`` service. Another
  serializer, a decorated ``InteropSerializer`` or one configured in another
  way is refused when the container is built; use ``none`` for such
  transports.
* With ``none``, and with ``interop`` without ``accept_headers``, every
  delivery over the transport starts a new trace with attempt 1. In the
  backend, the attempts before and after the transport appear as separate
  traces.
* The policy of the transport that actually sends or receives a message
  decides. A failure transport has a policy of its own, and an outbox takes
  over ``none`` from its target transport.
* With the kill switch, ``none`` and the removal of Insight stamp headers on
  ``interop`` transports stay active; only the export and the import of
  headers stop.
* The doctor checks the policy and the serializer of every transport, with a
  round trip of a probe message where it knows the serializer, and checks
  that message classes with a serialized type name are registered for
  decoding.

:doc:`Transports and Actions </reference/transports>` describes the policies
and the header contract in full.
