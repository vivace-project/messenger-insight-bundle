Transports and Actions
======================

Messages cross transports, and so does the metadata the bundle attaches to
them. This chapter explains what crosses a transport (the stamp policies and
the interop header contract), how the bundle inspects your transports, and
how authorized users retry and remove stored messages safely.

Stamp Policies
--------------

Each transport has one of three stamp policies:

============  ================================================================
Policy        What crosses the transport
============  ================================================================
``native``    The stamps of the bundle travel as native stamps in the
              serialized envelope. The serializer of the transport is not
              touched. This is the default.
``interop``   The metadata of the bundle crosses the transport only as
              ``x-insight-*`` headers of a native ``InteropSerializer``.
``none``      No stamp and no header of the bundle crosses the transport, in
              either direction.
============  ================================================================

Use ``native`` for transports that only your own application reads and
writes, ``interop`` for transports you share with another application that
uses this bundle or reads the headers, and ``none`` for transports to systems
that must not see any metadata of the bundle:

.. code-block:: yaml

    # config/packages/vivace_messenger_insight.yaml
    vivace_messenger_insight:
        transports:
            stamp_mode: native
            overrides:
                partner:
                    stamp_mode: interop
                reporting:
                    stamp_mode: none

    # config/packages/messenger.yaml
    framework:
        messenger:
            transports:
                partner:
                    dsn: '%env(PARTNER_TRANSPORT_DSN)%'
                    serializer: messenger.transport.interop_serializer
                reporting: '%env(REPORTING_TRANSPORT_DSN)%'

The policy of the transport that actually receives a message decides. A
derived outbox takes over the ``none`` policy of its target transport. Only
transports with ``interop`` or ``none`` are decorated; ``native`` transports
keep their serializer as configured.

``interop``
    The transport must use the native ``InteropSerializer``. The bundle builds
    a copy of it for each ``interop`` transport, with its own header mapper,
    and never registers a mapper globally. A serializer that is not a native
    ``InteropSerializer``, or one that is decorated or configured beyond its
    constructor arguments, fails the build. The native stamp headers of the
    bundle's stamp classes are removed when a message is sent and, before any
    native decoding, when one is received.

``none``
    The policy holds without exception: on the first send, on retries,
    failure forwarding, outbox relays and redispatches alike. Every delivery over a ``none`` boundary starts a
    trace of its own with attempt 1; labels and tags do not cross it.

Signing and Claim Checks
~~~~~~~~~~~~~~~~~~~~~~~~

The policy wraps the serializer of the transport inside the native signing
and claim-check serializers. When a message is sent, the stamps of the bundle
are removed before the message is signed; when one is received, the native
signature is verified on the unchanged data before the policy filters it. The
bundle adds no signing obligation of its own. For a transport on which
producers you do not fully trust can write, enable the native signing of the
transport (``sign: true``); see
:doc:`Security and Privacy </reference/security>`.

The Interop Header Contract, Version 1
--------------------------------------

On an ``interop`` transport, the bundle exchanges these headers:

+-------------------------------+------------------------------------------+-----------------------------+
| Header                        | Content                                  | Direction                   |
+===============================+==========================================+=============================+
| ``x-insight-trace-id``        | the trace id, a canonical lower-case     | export; import with         |
|                               | UUID                                     | ``accept_headers``          |
+-------------------------------+------------------------------------------+-----------------------------+
| ``x-insight-attempt``         | the last business attempt, 1 to          | export; import with         |
|                               | 999999999                                | ``accept_headers``          |
+-------------------------------+------------------------------------------+-----------------------------+
| ``x-insight-dispatched-at``   | the dispatch time in Unix milliseconds   | export; import with         |
|                               |                                          | ``accept_headers``          |
+-------------------------------+------------------------------------------+-----------------------------+
| ``x-insight-queued-at``       | the send time in Unix milliseconds       | export; import with         |
|                               |                                          | ``accept_headers``          |
+-------------------------------+------------------------------------------+-----------------------------+
| ``x-insight-label``           | the redacted label, valid UTF-8, at most | ``export_labels``;          |
|                               | 500 characters and 2000 bytes            | ``import_labels``           |
+-------------------------------+------------------------------------------+-----------------------------+
| ``x-insight-tags``            | the redacted tags as a JSON array of at  | ``export_tags``;            |
|                               | most 10 tags of 64 characters, at most   | ``import_tags``             |
|                               | 1024 bytes                               |                             |
+-------------------------------+------------------------------------------+-----------------------------+
| ``x-insight-schedule-run-id`` | the run id of a scheduled message,       | ``export_schedule_run_id``; |
|                               | without schedule or task names           | never imported              |
+-------------------------------+------------------------------------------+-----------------------------+

The four technical headers are exported while tracking is active; their
values are at most 64 bytes. Every other part of the exchange is off by
default and is configured per transport:

.. code-block:: yaml

    # config/packages/vivace_messenger_insight.yaml
    vivace_messenger_insight:
        transports:
            overrides:
                partner:
                    stamp_mode: interop
                    interop:
                        # take over the headers of messages received here
                        accept_headers: true
                        export_labels: true
                        import_labels: true
                        export_tags: true
                        import_tags: true

``import_labels`` and ``import_tags`` require ``accept_headers`` on the same
transport. An imported label is the lowest label source; imported tags are
added after the local ones, and reserved tags are never imported.

The bundle reads the headers defensively. Header names are compared without
regard to case. An invalid, oversized, ambiguous (the same name twice with
different values) or unknown header is ignored and counted, without its
value; reading a header never throws an exception. Payloads, handler results,
errors, tracking and capture settings, retry markers, reports and local
contexts never cross a transport as headers, and the native identity headers
are not duplicated.

.. caution::

    Imported values are observation data, not authenticated data: anybody
    who can write to the transport can set these headers. Accept them only
    from producers you trust, and keep producers of different trust on
    separate transports. ``messenger:insight:doctor``
    warns when ``interop`` transports accept headers differently.

Transport Redaction
-------------------

Before any sender serializes a message, the bundle redacts, validates and
limits its ``LabelStamp`` and ``TagsStamp``: on every send of a dispatch, and
when the outbox stores or relays a message. It removes reserved tags from
the tag stamps. If the redactor fails, the bundle removes the stamp instead
of sending an unfiltered value. Nothing else of the envelope changes.

With ``enabled: false``, label and tag stamps that your application sets
itself travel on ``native`` transports as your application set them.

Inspection
----------

The backend and the service
``Vivace\MessengerInsightBundle\Transport\QueueInspector`` list your
transports, failure transports and outboxes from the native Messenger
configuration, each with its capabilities: whether the bundle can count,
list, retry and remove its messages, and if not, why. Each transport counts
in its native way:

=================  ===========================================================
Transport          The count
=================  ===========================================================
Doctrine           The messages available now; delayed messages and messages
                   in progress are not counted.
Redis              The lag of the consumer group.
AMQP               The ready messages the broker reports.
In-memory          The messages of the current process only.
=================  ===========================================================

Counts are cached for ``transports.count_cache_ttl`` seconds (10), failed
counts for ``transports.error_cache_ttl`` seconds (5). A count that is not
known is shown as unknown, never as 0. Listings return
``transports.list_limit`` messages (50), at most
``transports.max_list_limit`` (500). A stored message that cannot be decoded
is listed as such and can never be retried.

The payload of a stored message is shown only when
``transports.allow_payload_view`` is ``true`` and the user has the payload
role; it is redacted like a captured payload. For a failed execution, the
backend can search the failure transports for the stored message of its
trace; it loads at most ``transports.failure_lookup_limit`` messages (500)
per failure transport and reports the hits and whether the search was
complete.

Administrative Actions
----------------------

Authorized users retry or remove stored transport messages, one by one or in
batches. The backend and the service
``Vivace\MessengerInsightBundle\Action\MessageActions`` apply the same rules;
an action runs in this order:

#. The capability is checked: the transport, the lock store and the sender
   safeguard must allow the action.
#. The bundle acquires a lock on the canonical native id of the message
   (within 2 seconds; 0.2 seconds for an item of a batch) and, under the
   lock, loads the message again through the selected receiver. The stored id
   must equal the requested one, and no transaction may be open on the
   connection of the transport.
#. For a retry, it prepares the native redispatch, removes historical delay
   stamps, checks the current routing and makes sure that no transaction is
   open on the target connections.
#. It confirms the lock, writes a durable ``pending`` audit entry on the
   journal connection, confirms the lock again, performs the change and
   completes the audit entry.

An action refused before the audit entry changes nothing and writes no
entry. No change happens without a durable audit entry before it.

Retry
~~~~~

Retry applies to the messages stored in failure transports; on other
transports it is not available. A retry sends a copy of the message through
the current routing and then removes the original. The senders are validated
before the first send:

* native Doctrine and Redis senders are accepted;
* AMQP only with publisher confirms (the transport option
  ``confirm_timeout``); a confirm proves that the broker received the
  message, not that a queue is bound to the exchange;
* ``SyncTransport`` and the in-memory transport are refused;
* any other sender only when your application declares it in
  ``transports.retry_declared_async_transports``; your application is then
  responsible for it being persistent and asynchronous.

The bundle adds a guard middleware to every message bus; an action
dispatches only through buses that carry it, so that the routing cannot
select an unsafe sender. The original is acknowledged only after a confirmed
send while the lock is still valid. Otherwise the result is ``unknown`` or
``partial`` with ``duplicate_possible``, and nothing is repeated
automatically.

A manual retry adds a ``ManualRetryStamp`` and the tag ``retry:manual`` to
the attempt it triggers, and only to that one; its queue time starts with
the new send. Native commands such as ``messenger:failed:retry`` keep their
native behavior and write no audit entry of the bundle.

Remove
~~~~~~

Regular remove is off by default. Enable it for a transport only after you
have checked that removing messages there is what you want:

.. code-block:: yaml

    # config/packages/vivace_messenger_insight.yaml
    vivace_messenger_insight:
        transports:
            # for all transports, or ...
            allow_remove: false
            overrides:
                # ... for one transport
                async:
                    allow_remove: true

Failure transports need no opt-in. AMQP transports never allow remove; Redis
transports only with ``delete_after_reject`` and not while the message is
delivered to a consumer. Transports that address the same physical target
(declared in ``transports.alias_groups``, or Doctrine transports with the same
connection, table and queue) must not allow contradictory removes.

Locks
~~~~~

Every action holds a lock in the store of ``locking.store``. Local stores
(``FlockStore``, ``SemaphoreStore``) work on one host. With an expiring store,
retry and remove on a transport are available only when the transport
declares ``transports.overrides.<name>.operation_timeout`` below
``locking.lease``: every step between two confirmations of the lock must end
within the lease. The declaration is yours; the
bundle does not enforce native timeouts. When the lock is lost during a send,
the result is ``unknown`` with ``duplicate_possible``.

The locks keep concurrent actions of the bundle apart. Workers, native
commands and other tools do not take them, and no transaction spans the send
of the copy and the acknowledgment of the original: an action gives no
exactly-once guarantee.

Batches
~~~~~~~

A batch acts on one transport, with at most 50 messages for a retry and 100
for a remove (``transports.retry.batch_limit``,
``transports.remove.batch_limit``) and a soft time budget of at most 15
seconds (``transports.batch_time_budget``); a running native operation is not
interrupted. The batch stops in a controlled way after an ``unknown`` or
``partial`` item or a systemic failure, and writes one audit entry for the
whole batch.

Results
~~~~~~~

Every action returns a typed result with the status of the change
(``success``, ``failed``, ``partial``, ``unknown``, ``not_found`` or
``not_processed``), a reason, the id and the status of its audit entry, and
the flag ``duplicate_possible``. The backend shows the status of the change
and the status of the audit entry separately. See
:doc:`Developer API </reference/public_api>`.
