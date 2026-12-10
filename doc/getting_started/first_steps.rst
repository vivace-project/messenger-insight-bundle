First Steps
===========

This chapter takes a short tour of Messenger Insight after the
:doc:`installation </getting_started/installation>`: what it records, how you
give your messages labels and tags, and where you find the results in the
backend and on the console. At its end, you know how to check the
installation and how to try the retention without deleting anything.

What Is Recorded
----------------

Take a message that your application sends to an asynchronous transport::

    // src/Message/SendInvoice.php
    namespace App\Message;

    final class SendInvoice
    {
        public function __construct(
            public readonly string $invoiceNumber,
        ) {
        }
    }

Start a worker as usual and dispatch a few messages:

.. code-block:: terminal

    $ php bin/console messenger:consume async

For every handler run of the worker, the bundle records one **execution** in
the journal: the message class, the transport and the bus, the outcome
(``handled``, ``retrying``, ``failed`` or ``skipped``), the attempt, the
worker, the deployed version, the times from the dispatch to the end of the
handlers, the run time and the memory peak, and, for a failure, the error
class, the message and the stack frames without arguments. A retry is a new
execution with the next attempt; all attempts of one message share a
**trace**.

Some things are not recorded by default:

* messages that are handled synchronously, without a transport. Opt in per
  message class with ``#[Tracked(sync: true)]`` or for all of them with
  ``tracking.sync: true``;
* the content of a message and the results of its handlers. Enable their
  capture per message with ``#[CapturePayload]`` and
  ``#[CaptureHandlerResults]``; the captured data passes your redactor and is
  limited in size;
* messages that you exclude with ``#[Untracked]`` or ``tracking.exclude``.

:doc:`Tracking </reference/tracking>` describes all fields and options.

Adding a Label and Tags
-----------------------

A list of class names is hard to read. Give each execution a **label** that
names the business object, and **tags** that group executions across message
classes:

.. code-block:: php

    // src/Message/SendInvoice.php
    namespace App\Message;

    use Vivace\MessengerInsightBundle\Attribute\Label;
    use Vivace\MessengerInsightBundle\Attribute\Tags;

    #[Label('Invoice {invoiceNumber}')]
    #[Tags('billing:invoice', 'customer:b2b')]
    final class SendInvoice
    {
        public function __construct(
            public readonly string $invoiceNumber,
        ) {
        }
    }

The placeholder ``{invoiceNumber}`` is read from the message when the
execution starts. Tags consist of lower-case letters, digits, ``.``, ``_``
and ``-``; the colon builds a hierarchy, so a search for ``billing`` also
finds ``billing:invoice``, and you never need to add the parent tag
yourself.

You can also set them for a single dispatch with stamps. A ``LabelStamp``
wins over the attribute; the tags of a ``TagsStamp`` are added before the
tags of the attribute::

    use Vivace\MessengerInsightBundle\Stamp\LabelStamp;
    use Vivace\MessengerInsightBundle\Stamp\TagsStamp;

    $bus->dispatch(new SendInvoice('2026-0042'), [
        new LabelStamp('Invoice 2026-0042 (reminder)'),
        new TagsStamp('billing:reminder'),
    ]);

The :doc:`Labels and Tags </cookbook/recipe_labels_and_tags>` recipe shows
resolvers, the integration of mails and console commands, and how to choose
good labels and tags.

Opening the Backend
-------------------

Log in to your Vivace admin with a user that has
``ROLE_MESSENGER_INSIGHT_ADMIN``. The menu has a new group, ``Messenger``,
with these pages:

**Dashboard** (``/admin/messenger-insight``)
    The key figures of the last 24 hours, the throughput per hour, the
    workers, the transports, and the latest failures and executions. The
    areas refresh by themselves while the browser tab is visible.
**Executions**
    The journal, newest first, with filters for the period, the outcome, the
    class, the transport, the tag, the label and more. The filters are part
    of the URL, so you can bookmark and share a filtered list.
**Transports**
    Your transports and failure transports with their message counts, the
    stored messages and, where it is safe, retry and remove.
**Workers**
    The running workers with their activity and counters.
**Schedules**
    Your native schedules, with pause, resume and manual trigger. This page
    exists only with the scheduler integration.
**Statistics**
    Key figures, a throughput chart and groups for any period.
**Audit**
    Every administrative action, who did it, when and with which result.

The list shows the last seven days by default. Filters that search in texts,
such as the label, a tag or the error text, accept a period of at most seven
days; exact identities, such as a trace id, have no limit.

Reading an Execution
--------------------

Click an execution in the list. The overview shows the outcome and attempt,
the identities (execution, trace, message, correlation, causation, worker)
and the times with the durations derived from them:

``wait_ms``
    From the send to the transport until the worker received the message.
``queue_latency_ms``
    The same, but only from the moment the message was due; a planned delay
    does not count.
``run_ms``
    The processing time of the handlers.

A value that is unknown stays empty, never 0. The tabs below the overview
show the details:

**Error**
    The error class and message, further failures of other handlers and the
    stack frames, without their arguments.
**Handlers**
    Every handler with its status, run time, memory delta and, if captured,
    its result.
**Payload**
    The captured message, only if capture was enabled for it and you have
    the role ``ROLE_MESSENGER_INSIGHT_PAYLOAD``.
**Trace**
    All observed attempts of the same message, for example two ``retrying``
    attempts and the final ``handled`` one.
**Flow**
    The messages that caused this one and the messages it caused. This tab
    needs the native identity stamps (``framework.messenger.identity_stamps``).
**Scheduler run** and **Same message**
    The other executions of the same scheduler run, or of the same native
    message id.

For a ``failed`` or ``retrying`` execution, the button *Search failure
messages* looks for the message in your failure transports, where you can
retry it.

The Dashboard and the Statistics
--------------------------------

The dashboard answers "is everything fine right now?". The statistics page
answers "how did it go?": for a period you choose, it shows how many
executions were ``handled``, ``failed``, ``retrying`` and ``skipped``, the
failure and retry rates, the throughput, and the average and maximum of the
wait time, the queue latency, the run time and the memory. The group table
breaks these figures down by message class, transport, root tag, execution
mode or deployment, and exports as CSV.

A rate with nothing to compare stays unknown instead of showing 0 %. The
figures come from shared snapshots that live a few seconds; a snapshot that
is older than its lifetime shows when it was computed.

The same figures are available on the console. The live view redraws every
second until you press ``q``; ``--once`` prints one view and ends:

.. code-block:: terminal

    $ php bin/console messenger:insight
    $ php bin/console messenger:insight --once --period=1h

Running the Doctor
------------------

The doctor checks your installation without changing anything:

.. code-block:: terminal

    $ php bin/console messenger:insight:doctor

Read the warnings: they tell you, for example, that your lock store works on
one host only, or which administrative actions are disabled and why. With
``-v`` the doctor shows the details of every check. Run it after every
deployment; in your CI pipeline, ``--strict`` lets warnings fail as well, once
you have resolved them.

A First Prune Dry Run
---------------------

The journal keeps executions until ``messenger:insight:prune`` deletes them,
by default ``handled`` executions after 14 days and ``failed`` ones after
90 days. Before you add the command to your cron jobs, see what it would do:

.. code-block:: terminal

    $ php bin/console messenger:insight:prune --dry-run

A dry run counts what the configured retention would delete now and changes
nothing: no deletion, no lock and no audit entry. Options narrow the run, for
example to the ``handled`` executions of one transport that are older than
seven days:

.. code-block:: terminal

    $ php bin/console messenger:insight:prune --outcome=handled --transport=async --older-than=7d --dry-run

When the numbers look right, run the command daily from cron, as shown in
:doc:`Installation </getting_started/installation>`.
:doc:`Retention and Pruning </reference/retention>` explains all options,
and :doc:`The Backend </reference/backend>` describes the pages in detail.
