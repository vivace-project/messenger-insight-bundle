Labels and Tags
===============

Out of the box, the execution list shows message classes. When a worker
handles thousands of ``SendInvoice`` messages a day, every line looks the
same, and the question "what happened to invoice 2026-0042?" has no quick
answer. Two kinds of metadata solve this:

* A **label** describes the individual execution in words: "Invoice
  2026-0042", "Import customers.csv". It is one short text.
* **Tags** put executions into categories across message classes:
  ``billing:invoice``, ``customer:b2b``, ``import``. You filter, count and
  prune by them.

Both are resolved when an execution starts, from the message as the worker
received it, and stored with the execution.

Setting a Label
---------------

The label comes from the first of these sources that yields a non-empty
text:

#. a ``LabelStamp`` of the dispatch;
#. the ``#[Label]`` attribute of the message class, of a parent class or of
   an interface;
#. your label resolvers, in the order of their priority;
#. the integrations of the bundle for mails and console commands;
#. the message itself, if it implements ``Stringable``;
#. a label imported from an ``interop`` transport that accepts it.

The attribute takes a template. Placeholders in braces are read from the
message with the PropertyAccess component, so paths like
``{customer.number}`` work as well:

.. code-block:: php

    // src/Message/SendInvoice.php
    namespace App\Message;

    use Vivace\MessengerInsightBundle\Attribute\Label;

    #[Label('Invoice {invoiceNumber} for customer {customer.number}')]
    final class SendInvoice
    {
        // ...
    }

A placeholder accepts scalars, ``Stringable`` objects and backed enums. When
one placeholder cannot be read, the attribute yields no label and the next
source applies; the processing of the message is never affected.

For a single dispatch, a ``LabelStamp`` wins over everything else::

    use Vivace\MessengerInsightBundle\Stamp\LabelStamp;

    $bus->dispatch(new ImportCustomers($file), [
        new LabelStamp(sprintf('Import %s', basename($file))),
    ]);

When the label depends on more than one message class, write a resolver. It
gets the envelope and returns a label or ``null``:

.. code-block:: php

    // src/Insight/OrderLabelResolver.php
    namespace App\Insight;

    use App\Message\OrderMessageInterface;
    use Symfony\Component\Messenger\Envelope;
    use Vivace\MessengerInsightBundle\Metadata\LabelResolverInterface;

    final class OrderLabelResolver implements LabelResolverInterface
    {
        public function resolve(Envelope $envelope): ?string
        {
            $message = $envelope->getMessage();

            return $message instanceof OrderMessageInterface
                ? 'Order '.$message->getOrderNumber()
                : null;
        }
    }

With autoconfiguration, the class needs no service configuration: the bundle
tags it with ``vivace_messenger_insight.label_resolver``. To order several
resolvers, give this service tag a ``priority`` attribute; the first resolver
that returns a label wins. An exception of a resolver is caught and logged,
and the next source applies. Resolvers run in the worker before every tracked
execution, so keep them fast.

The bundle labels two kinds of native messages itself:

* ``SendEmailMessage`` of the Mailer component: the subject and the number of
  recipients. The addresses appear only with ``mailer.recipient_in_label:
  true``; the mail itself is never stored.
* ``RunCommandMessage`` of the Console component: the command name, for
  example ``RunCommandMessage: app:import``, never its arguments or options.

Every label passes your ``DataRedactorInterface`` service before it is
stored, and is cut to ``limits.label_length`` (500) characters.

Setting Tags
------------

A tag consists of segments of lower-case letters, digits, ``.``, ``_`` and
``-``, separated by colons. Tags are case-sensitive, at most
``limits.tag_length`` (64) characters long, and an execution has at most
``limits.max_tags`` (10) of them. Invalid tags are dropped and counted, never
corrected.

Unlike the label, tags of all sources are merged, in this order:

#. the ``TagsStamp`` stamps of the dispatch;
#. the technical tags of the bundle;
#. the ``#[Tags]`` attributes of the message class, its parent classes and
   its interfaces;
#. the tags of your tag resolvers;
#. the tags of the mail integration;
#. tags imported from an ``interop`` transport that accepts them.

Duplicates are removed, the first occurrence wins, and when more than
``limits.max_tags`` valid tags come together, the first ones in this order
are kept.

.. code-block:: php

    use Vivace\MessengerInsightBundle\Attribute\Tags;
    use Vivace\MessengerInsightBundle\Stamp\TagsStamp;

    #[Tags('billing:invoice')]
    final class SendInvoice
    {
        // ...
    }

    $bus->dispatch(new SendInvoice('2026-0042'), [
        new TagsStamp('billing:reminder', 'customer:b2b'),
    ]);

A tag resolver implements
``Vivace\MessengerInsightBundle\Metadata\TagResolverInterface``; its
``resolve(Envelope $envelope): iterable`` method returns the tags for an
envelope. It is autoconfigured with the tag
``vivace_messenger_insight.tag_resolver`` and works like a label resolver,
except that the tags of all resolvers are merged.

Reserved Tags
~~~~~~~~~~~~~

The tags ``mail``, ``schedule``, ``manual`` and ``retry:manual``, and every
tag below them such as ``schedule:nightly``, belong to the integrations of
the bundle. They mark facts that the bundle observed: a mail, a scheduler
run, a manual trigger, a manual retry. Your stamps, attributes and resolvers
cannot set them; such tags are dropped. A reserved tag is still no proof of
authorization.

Searching by Tag
----------------

Tags are hierarchical. The journal stores every prefix of every tag, so a
search for ``billing`` finds ``billing``, ``billing:invoice`` and
``billing:invoice:reminder``. You never need to add the parent tags
yourself.

In the backend
    The tag filter of the execution list takes one tag, for example
    ``/admin/messenger-insight/executions/list?tag=billing&period=24h``.
    Like the label filter, it searches in texts, so its period may be at most
    seven days.
In the statistics
    The same tag filter applies to the key figures. The group table can also
    group by **root tag**, the first segment of each tag, for a period of at
    most 24 hours. An execution with ``billing:invoice`` and ``customer:b2b``
    counts once for ``billing`` and once for ``customer``; the total row is
    computed separately and is no sum of the groups.
When pruning
    ``--tag`` selects executions that have the tag or a tag below it, and
    ``--not-tag`` excludes them:

    .. code-block:: terminal

        $ php bin/console messenger:insight:prune --tag=import --older-than=3d --dry-run

In your code
    The read services take the same filter::

        use Vivace\MessengerInsightBundle\Read\ExecutionFilter;
        use Vivace\MessengerInsightBundle\Read\ExecutionRepository;

        $filter = ExecutionFilter::fromQuery(
            ['period' => '24h', 'tag' => 'billing', 'outcome' => 'failed'],
            new \DateTimeImmutable(),
            new \DateTimeZone('Europe/Zurich'),
        );
        $page = $executionRepository->list($filter, null, 50);

Choosing Labels and Tags
------------------------

* Put the individual object into the **label**: a number, a file name, a
  short description that support staff can search for. Put categories into
  **tags**: a domain, a channel, a customer segment. An id in a tag makes
  every execution a category of its own.
* Plan the **roots** of your tags. The statistics group by the first
  segment, so roots like ``billing``, ``import`` or ``customer`` give useful
  groups, while a root per message class repeats the class grouping.
* Keep the number of tags per execution small. Since the bundle keeps only
  the first ``limits.max_tags`` tags, set the most important ones in the
  dispatch stamp or the attribute.
* Mind privacy. Labels and tags are shown to everyone who may see the
  execution list, and they are part of the exports. Leave personal data out
  of them, or remove it in your ``DataRedactorInterface`` service.
* Labels and tags also travel with the message. They are redacted and
  validated before every send; on ``interop`` transports they cross only when
  you export them, and on ``none`` transports never.

:doc:`Tracking </reference/tracking>` describes the label and tag options in
full, and :doc:`Security and Privacy </reference/security>` the redactor.
