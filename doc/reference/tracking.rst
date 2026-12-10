Tracking
========

The bundle records the work of your message handlers in a journal of three
tables on your database. It hooks into Symfony Messenger only through the
native extension points (middleware, events, stamps, receivers and schedule
providers), and it never stops your handlers from running: when the journal
is not available, your messages are processed as before. This chapter
explains what is recorded, how you choose the messages, how labels and tags
are formed, what is captured and how parallel workers report their results.
:doc:`Architecture </reference/architecture>` shows how the parts fit
together.

What Is Recorded
----------------

The journal stores one **execution** per observed handler run of a delivery,
with its **outcome**:

================  =============================================================
Outcome           Meaning
================  =============================================================
``handled``       The Messenger processing was observed as successful,
                  including the outcome of the transaction. This says nothing
                  about every side effect of your business code.
``retrying``      The attempt failed and the message was sent for a retry.
``failed``        The attempt failed and the message went to the failure
                  transport or was rejected.
``skipped``       No attempt: a duplicate detected by the native inbox, or a
                  run of a paused schedule.
================  =============================================================

A **trace** groups the attempts of one logical message: the bundle adds a
``TraceStamp`` with a UUIDv7 when the message is first dispatched, and every
retry keeps it. The **attempt** counts the business attempts of the trace,
automatic and manual retries alike. Follow-up messages that a handler
dispatches start a trace of their own.

An execution exists only when a handler run was positively observed. A
missing handler, a decoding failure or a failing middleware before the first
handler creates no execution. The bundle invents no attempts and gives no
exactly-once guarantee.

Every execution stores:

* the identifiers: execution, trace and attempt, and the message, correlation
  and causation ids of the native identity stamps (only with
  ``framework.messenger.identity_stamps``);
* the message class, the label and the tags;
* the transport, the bus, the mode (``sync`` or ``async``), the worker and the
  deployment (``application_version``);
* the times in UTC with milliseconds: dispatched, queued, available, received,
  started and finished, and from them the wait time, the queue latency and
  the run time;
* the indicative memory peak and the redelivery count;
* the handlers that ran, with their memory deltas and, when captured, their
  results;
* for failures: the error class, the error message and the error details with
  stack frames without arguments;
* the scheduler fields of a scheduled message (see
  :doc:`Scheduler Integration </reference/scheduler>`);
* the payload, only when it is captured.

Choosing the Messages
---------------------

Asynchronous processing by a worker is tracked by default
(``tracking.async: true``); synchronous processing is not
(``tracking.sync: false``). Change the defaults in the configuration, and
exclude classes or interfaces you never want to see:

.. code-block:: yaml

    # config/packages/vivace_messenger_insight.yaml
    vivace_messenger_insight:
        tracking:
            exclude:
                - App\Message\Ping
                - App\Message\InternalMessageInterface

To decide per message class, use the attributes ``#[Tracked]`` and
``#[Untracked]``::

    // src/Message/SendInvoice.php
    namespace App\Message;

    use Vivace\MessengerInsightBundle\Attribute\Tracked;

    // tracked also when it is handled synchronously
    #[Tracked(sync: true)]
    final class SendInvoice
    {
        // ...
    }

``#[Untracked(onlyWithoutHandler: true)]`` excludes a message only when the
native handler middleware found no handler for it; otherwise it is tracked as
usual. To decide for one dispatch, add a ``TrackedStamp`` or an
``UntrackedStamp``::

    use Vivace\MessengerInsightBundle\Stamp\TrackedStamp;

    $bus->dispatch(new SendInvoice($invoiceId), [new TrackedStamp(sync: true)]);

The rules are applied in this order:

#. the stamps of the dispatch;
#. the attributes of the message class;
#. the attributes of its parent classes and interfaces;
#. the configuration (``tracking.async``, ``tracking.sync`` and
   ``tracking.exclude``).

The first level with a ``Tracked`` that applies decides. Within one level,
``Untracked`` wins, and a plain ``Untracked`` wins over one with
``onlyWithoutHandler``. A ``Tracked`` without ``sync: true`` does not apply to
a synchronous dispatch. A ``TraceStamp`` alone does not make a message
tracked.

``tracking.auto_trace`` controls whether the bundle creates trace stamps
automatically, independently of these rules; ``auto_trace`` below
``transports.overrides.<name>`` changes it for the messages received on one
transport.

Labels
------

A label is a short text that makes an execution recognizable in lists, for
example ``Invoice 4711``. The bundle takes the first label it finds in these
sources:

#. a ``LabelStamp`` of the dispatch;
#. the ``#[Label]`` attribute of the message class, its parent classes or
   interfaces;
#. your label resolvers;
#. the mail and console integration (see below);
#. the string of a message that implements ``Stringable``;
#. a label imported from an interop transport (see
   :doc:`Transports and Actions </reference/transports>`).

The ``#[Label]`` attribute takes a template whose ``{placeholders}`` are read
from the message with the PropertyAccess component. If a placeholder cannot
be read, the attribute yields no label and the next source applies::

    // src/Message/SendInvoice.php
    namespace App\Message;

    use Vivace\MessengerInsightBundle\Attribute\Label;
    use Vivace\MessengerInsightBundle\Attribute\Tags;

    #[Label('Invoice {invoiceId}')]
    #[Tags('billing', 'billing:invoice')]
    final class SendInvoice
    {
        public function __construct(
            public readonly int $invoiceId,
        ) {
        }
    }

A label resolver is a service that implements
``Vivace\MessengerInsightBundle\Metadata\LabelResolverInterface``. With
autoconfiguration it is registered automatically (tag
``vivace_messenger_insight.label_resolver``, which accepts a ``priority``).
Return ``null`` when your resolver has no label for the message::

    // src/Insight/ImportLabelResolver.php
    namespace App\Insight;

    use App\Message\ImportFile;
    use Symfony\Component\Messenger\Envelope;
    use Vivace\MessengerInsightBundle\Metadata\LabelResolverInterface;

    final class ImportLabelResolver implements LabelResolverInterface
    {
        public function resolve(Envelope $envelope): ?string
        {
            $message = $envelope->getMessage();

            return $message instanceof ImportFile ? 'Import '.$message->fileName : null;
        }
    }

A resolver that throws an exception is skipped and logged. Every label is
redacted (see :doc:`Security and Privacy </reference/security>`) and cut to
``limits.label_length`` characters (500 by default) before it is stored.

Tags
----

Tags classify executions, for example by business area. A tag consists of
segments of lower-case letters, digits, ``.``, ``_`` and ``-``, separated by
``:``, such as ``billing`` or ``billing:invoice``. Tags are hierarchical in
filters: ``billing`` also finds ``billing:invoice``.

The bundle collects the tags of a ``TagsStamp`` of the dispatch, of the
``#[Tags]`` attributes of the class, its parents and interfaces, of your tag
resolvers (services implementing
``Vivace\MessengerInsightBundle\Metadata\TagResolverInterface``, tag
``vivace_messenger_insight.tag_resolver``), of the integrations of the bundle
and, last, suitable tags imported from an interop transport. It validates,
deduplicates and redacts them and keeps at most ``limits.max_tags`` tags
(10) of at most ``limits.tag_length`` characters (64)::

    use Vivace\MessengerInsightBundle\Stamp\TagsStamp;

    $bus->dispatch(new SendInvoice($invoiceId), [new TagsStamp('billing:reminder')]);

Some tags are reserved for the bundle: ``mail``, ``schedule``, ``manual`` and
``retry:manual``, each with every tag below it (``schedule:nightly``,
``mail:newsletter``, ...). Only the integration of the bundle that observed
the matching event sets them; the bundle removes them from the tags of your
stamps, attributes and resolvers, and never imports them.

Mail and Console Messages
~~~~~~~~~~~~~~~~~~~~~~~~~

Without any code of yours, the bundle labels two kinds of native messages:

* ``SendEmailMessage`` of the Mailer component: the subject and the number of
  recipients, for example ``Your invoice (1 recipient)``; the recipient
  addresses only with ``mailer.recipient_in_label: true``. The tags are
  ``mail`` and ``mail:<value>`` for each ``X-Tag`` header of the email. The
  payload of a mail message is never stored, whatever the capture settings
  say. ``mailer.enabled: false`` turns this integration off.
* ``RunCommandMessage`` of the Console component: ``RunCommandMessage:
  app:import`` when the input starts with a command name; arguments and
  options never appear in the label. Any other input gives the label
  ``RunCommandMessage``.

Capturing Payloads and Handler Results
--------------------------------------

The bundle does not store payloads or handler results unless you ask for
it. Turn capture on for all messages in the configuration
(``tracking.capture_payload``, ``tracking.capture_handler_results``), or for
single message classes or dispatches::

    use Vivace\MessengerInsightBundle\Attribute\CaptureHandlerResults;
    use Vivace\MessengerInsightBundle\Attribute\CapturePayload;

    #[CapturePayload]
    #[CaptureHandlerResults]
    final class ImportFile
    {
        // ...
    }

The stamps ``CapturePayloadStamp`` and ``CaptureHandlerResultsStamp`` do the
same for one dispatch. An explicit ``false``, such as
``#[CapturePayload(false)]`` or ``new CapturePayloadStamp(false)``, excludes
the data whatever another source says.

Captured data is redacted and limited before it is stored, and the stored
payload is shown only to users with the payload role. Stack traces never
contain arguments; ``tracking.capture_stacktrace`` and
``tracking.capture_memory`` turn the stack frames and the memory figures off.
:doc:`Security and Privacy </reference/security>` describes the redactor and
the limits.

The Journal Never Blocks Your Messages
--------------------------------------

Tracking is fail-open. A failing journal never changes the outcome of your
message processing; the journal writer is bounded instead:

* the time budgets of ``journal.timeouts`` limit each SQL operation of the
  journal connection;
* a failed insert is repeated at most once, with the same execution id;
* after ``journal.circuit_breaker.failure_threshold`` consecutive failures,
  the circuit breaker skips all inserts for
  ``journal.circuit_breaker.cooldown`` seconds.

The price is that a journal outage can lose executions. The journal is an
observation of your processing, not a record you can rely on for business
decisions.

Parallel Workers: the Report Channel
------------------------------------

With ``messenger:consume --concurrency``, your handlers run in executor
processes, while the worker that received the message decides about retries
and acknowledgments. The executors report their results to that worker
through the cache pool ``tracking.report_cache_pool``: each report follows a
strict, versioned format, lives ``tracking.report_ttl`` seconds and is at most
``tracking.report_max_bytes`` large. Reports are redacted before they are
published.

The pool must be shared by the receiving process and its executors. The
default filesystem pool works when they run on the same host. If the pool is
not available, successful executions without a report are not written to the
journal; damaged or oversized reports are refused.

Inbox, Outbox and Identities
----------------------------

The bundle works with the native inbox, outbox and identity stamps of
Messenger:

* **Inbox**: with ``framework.messenger.identity_stamps: true`` and an inbox
  transport, a duplicate that the native inbox positively detects is recorded
  as a ``skipped`` execution with ``skip_reason`` ``inbox_duplicate`` and no
  attempt. The detection depends on the internal structure of the native
  inbox middleware; ``messenger:insight:doctor`` reports whether it works.
* **Outbox**: storing a message in the outbox and relaying it create no
  execution and no attempt. ``queued_at`` is the time of the relay into the
  target transport.
* **Identities**: the message, correlation and causation ids come from the
  native identity stamps; the bundle never enables them. With them, the
  backend shows the **flow** of a message: the executions linked by
  correlation and causation, bounded by ``flow.max_nodes`` (200) and
  ``flow.max_depth`` (30).

The Kill Switch
---------------

``enabled: false`` switches the bundle off: no tracking, no journal writes,
no worker monitoring and no administrative action. The switch is static: you
rebuild the container and restart the workers to change it. The Doctrine
mapping, the public stamp classes and the privacy boundaries of the
transports stay, and ``messenger:insight:doctor`` remains available. See
:doc:`Configuration </reference/configuration>` and
:doc:`Security and Privacy </reference/security>`.
