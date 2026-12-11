Security and Privacy
====================

The journal can contain personal or confidential data, and the backend can
change your transports and schedules. This chapter collects the rules that
protect both: who may see and do what, what the bundle stores, how every
change is audited, and where the trust boundaries of your transports are.

Your application stays responsible for its concrete privacy rules: what the
redactor removes, how long data is kept, and how tenants are separated. The
bundle does not anonymize anything on its own.

Roles and Rights
----------------

The backend has its own roles. Each page, fragment, block, detail, related
query, action and export checks them on the server, on every request; a
hidden button or a missing menu entry is no protection, and no value of a
request counts as a proof of rights. Some functions need two roles:

+---------------------------------------------------+-----------------------------------------------------+
| Role                                              | Allows                                              |
+===================================================+=====================================================+
| ``ROLE_MESSENGER_INSIGHT_VIEW``                   | The dashboard, transports, workers, schedules and   |
|                                                   | statistics, their blocks and the statistics CSV;    |
|                                                   | the search for the stored message of a failed       |
|                                                   | execution.                                          |
+---------------------------------------------------+-----------------------------------------------------+
| ``ROLE_MESSENGER_INSIGHT_ADMIN_EXECUTION_LIST``   | The list of executions.                             |
+---------------------------------------------------+-----------------------------------------------------+
| ``ROLE_MESSENGER_INSIGHT_ADMIN_EXECUTION_VIEW``   | The detail of an execution.                         |
+---------------------------------------------------+-----------------------------------------------------+
| ``ROLE_MESSENGER_INSIGHT_ADMIN_EXECUTION_DELETE`` | Deleting executions.                                |
+---------------------------------------------------+-----------------------------------------------------+
| ``ROLE_MESSENGER_INSIGHT_ADMIN_EXECUTION_EXPORT`` | Exporting executions, together with the list role.  |
+---------------------------------------------------+-----------------------------------------------------+
| ``ROLE_MESSENGER_INSIGHT_PAYLOAD``                | The stored payload in the detail, together with the |
|                                                   | detail role; the live payload of a transport        |
|                                                   | message, together with the view role.               |
+---------------------------------------------------+-----------------------------------------------------+
| ``ROLE_MESSENGER_INSIGHT_RETRY``,                 | Retrying and removing transport messages, together  |
| ``ROLE_MESSENGER_INSIGHT_REMOVE``                 | with the view role.                                 |
+---------------------------------------------------+-----------------------------------------------------+
| ``ROLE_MESSENGER_INSIGHT_PAUSE``,                 | Pausing and resuming, and triggering tasks,         |
| ``ROLE_MESSENGER_INSIGHT_TRIGGER``                | together with the view role.                        |
+---------------------------------------------------+-----------------------------------------------------+
| ``ROLE_MESSENGER_INSIGHT_ADMIN_AUDIT_LIST``,      | The audit list and the detail of an audit entry.    |
| ``ROLE_MESSENGER_INSIGHT_ADMIN_AUDIT_VIEW``       |                                                     |
+---------------------------------------------------+-----------------------------------------------------+
| ``ROLE_MESSENGER_INSIGHT_ADMIN_AUDIT_EXPORT``     | Exporting the audit, together with the audit list   |
|                                                   | role.                                               |
+---------------------------------------------------+-----------------------------------------------------+
| ``ROLE_MESSENGER_INSIGHT_ADMIN``                  | All roles above.                                    |
+---------------------------------------------------+-----------------------------------------------------+

The bundle adds ``ROLE_MESSENGER_INSIGHT_ADMIN`` with all other roles to the
role hierarchy of your application, unless you set
``admin.role_hierarchy: false``. Give your user groups the roles they need,
for example:

.. code-block:: yaml

    # config/packages/security.yaml
    security:
        role_hierarchy:
            ROLE_SUPPORT:
                - ROLE_MESSENGER_INSIGHT_VIEW
                - ROLE_MESSENGER_INSIGHT_ADMIN_EXECUTION_LIST
                - ROLE_MESSENGER_INSIGHT_ADMIN_EXECUTION_VIEW
            ROLE_OPERATIONS:
                - ROLE_SUPPORT
                - ROLE_MESSENGER_INSIGHT_RETRY
                - ROLE_MESSENGER_INSIGHT_PAUSE
            ROLE_SUPER_ADMIN:
                - ROLE_MESSENGER_INSIGHT_ADMIN

The two admins of the bundle check these roles with a role security handler
of their own, whatever ``vivace_admin.security.handler`` says. A role
never re-enables a function that the configuration or a missing safe
capability disables: with ``transports.allow_payload_view: false``, no role
shows a live payload, and without a suitable lock store, no role can retry a
message.

The actor of a backend action is the authenticated user; an action without
one is refused. On the command line, the actor is ``cli:<user>`` or the value
of ``--actor``. Code that calls the action services passes an
``ActionContext`` and must build it from a trusted source (see
:doc:`Developer API </reference/public_api>`): the services themselves
authorize nothing.

What the Bundle Stores
----------------------

By default, the journal holds the metadata of each execution: ids, class,
label, tags, transport, worker, times, and for failures the error class,
message and details with stack frames. It does **not** store payloads or
handler results unless you enable their capture (see
:doc:`Tracking </reference/tracking>`). Some rules hold whatever you
configure:

* the payload of a mail message (``SendEmailMessage``) is never stored;
* stack frames never contain arguments;
* an explicit ``false`` of an attribute or stamp, such as
  ``#[CapturePayload(false)]``, excludes the data whatever another source
  says.

Every captured value is bounded. The limits below are the largest values;
you can only lower them (the options are below ``limits``, except the size of
a report):

======================================  ============  ===========================
Data                                    Limit         Option
======================================  ============  ===========================
Payload                                 64 KiB        ``payload_bytes``
Handler result                          16 KiB        ``handler_result_bytes``
Handler details                         128 KiB       ``handler_details_bytes``
Error message                           8 KiB         ``error_message_bytes``
Error details                           32 KiB        ``error_details_bytes``
Stack frames                            20            ``stacktrace_frames``
Normalization depth                     3             ``normalization_depth``
Label                                   500 chars     ``label_length``
Tags                                    10 of 64      ``max_tags``, ``tag_length``
Report of a parallel worker             256 KiB       ``tracking.report_max_bytes``
======================================  ============  ===========================

The limits are measured on the stored encoding. They bound how far the bundle
traverses the data, but not your code that runs during the traversal, such as
``JsonSerializable`` or ``Stringable`` implementations, resolvers and the
redactor.

Redaction
---------

A service implementing
``Vivace\MessengerInsightBundle\Privacy\DataRedactorInterface`` redacts
payloads, handler results, error data, labels and tags **before** they are
normalized and stored, and before a worker publishes a report in the report
channel. The default ``NullDataRedactor`` changes nothing; replace it to apply
your privacy rules (see :doc:`Developer API </reference/public_api>`). If the
redactor throws an exception, the affected data is omitted; it is never
stored unfiltered.

The same redactor protects the transports: before a message is sent, also
into or out of an outbox, its label and tag stamps are redacted, validated
and limited, and removed if the redactor fails. The live payload of a stored
transport message, and the error message shown with it, are redacted before
the backend shows them.

Payload Access
--------------

A stored payload is shown only when it was captured and the user has both
``ROLE_MESSENGER_INSIGHT_PAYLOAD`` and
``ROLE_MESSENGER_INSIGHT_ADMIN_EXECUTION_VIEW``; the read services return it
only with ``ReadAccess::withPayload()``. The live payload of a transport
message needs the payload role, the view role and
``transports.allow_payload_view: true``.

Lists, exports and events never contain payloads, handler results or error
details. Exports also leave out stack traces, even for users with the
payload role, and the live view of the console shows no message content
beyond class names.

Changes Need POST, CSRF and a Confirmation
------------------------------------------

Every change in the backend is a POST request with a CSRF token: retry,
remove, pause, resume, trigger, the deletion of executions and the exports
of executions and audit entries. Actions on transports and schedules show a
confirmation first; the first POST changes nothing. Deleting an execution
shows a confirmation page before the deleting POST. The administrative
commands ask for a confirmation in an interactive terminal.

Live fragments of the backend are sent with ``Cache-Control: no-store``. The
cursor of the execution list is bound to its filter and protected by an HMAC
with a key derived from the secret of your application.

Audit First
-----------

Every administrative change writes a durable audit entry on the journal
connection **before** it changes anything. If the
entry cannot be written, nothing changes. After the change, the bundle
completes the entry with the result; if the completion fails, the entry stays
``pending`` and the change is never repeated. A request that is refused
before the audit entry changes nothing and writes no entry.

These actions are audited, with the action name stored in the entry:

* retry and remove of transport messages (``retry``, ``remove``,
  ``batch_retry``, ``batch_remove``);
* the deletion of executions (``execution_delete``,
  ``batch_execution_delete``);
* pause, resume and manual trigger (``schedule_pause``, ``schedule_resume``,
  ``batch_schedule_resume``, ``schedule_trigger``);
* pruning (``journal_prune``, ``orphan_pause_cleanup``);
* the exports of executions and audit entries (``execution_export``,
  ``audit_export``).

An entry records the action, the actor, the source (``backend``, ``cli`` or
``api``), the target, the reason, the bounded details, the status and the
times. The source is recorded; it grants nothing. Native commands such as
``messenger:failed:retry`` write no entry, and the audit is no tamper-proof
compliance archive. ``retention.audit`` (365 days) decides how long entries
are kept.

Locks
-----

Every administrative action takes a lock of the store in ``locking.store``,
checks its preconditions again under the lock, and confirms the lock before
each step that changes something. When the lock is lost during a send, the
original is not acknowledged, and the result is ``unknown`` with
``duplicate_possible``. A capability is disabled rather than run unsafely:
without a lock store that locks across processes, the administrative
actions are not available; with an expiring store, retry and remove need a
declared ``operation_timeout`` below ``locking.lease`` (see
:doc:`Transports and Actions </reference/transports>`).

Trust Boundaries
----------------

The stamp policy of a transport decides how far you trust the other side:

``native``
    The stamps of the bundle travel as native stamps, so they come from your
    own application. Use this policy for transports that only your
    application writes.

``interop``
    Only the ``x-insight-*`` headers cross the transport. The native stamp
    headers of the bundle are removed in both directions, outgoing and,
    before any native decoding, incoming. Headers from outside are **not
    authenticated**: they are accepted only with ``accept_headers``, are
    validated and bounded, and invalid ones are ignored and counted. An
    imported label is the lowest label source, reserved tags are never
    imported, and a scheduler run id is never imported.

``none``
    No stamp and no header of the bundle crosses the transport, in either
    direction.

Signing is the native integrity protection of a transport. The stamp policy
sits inside the native signing chain: stamps of the bundle are removed before
a message is signed, and a signature is verified on the unchanged data before
the policy filters it. If producers you do not fully trust can write to a
transport, enable the native signing of that transport (``sign: true``); a
producer without the signing key then cannot add stamps. The bundle does not
support unsigned ``interop`` transports with untrusted producers as safe. Keep producers of different trust on separate
transports; ``messenger:insight:doctor`` warns when ``interop`` transports
accept headers differently.

Stamps of the bundle are observation data, not proofs: a
``ManualRetryStamp``, for example, marks a manual retry but proves no
authorization.

Privacy Limits With the Kill Switch
-----------------------------------

With ``enabled: false``, tracking, the journal and the export and acceptance
of interop headers are off. The privacy boundaries of the transports stay
active:

* the ``none`` policy still lets no stamp or header of the bundle cross;
* ``interop`` transports still remove the stamp headers of the bundle;
* local stamps of the bundle still never cross a transport.

Label and tag stamps that your application sets itself then travel on
``native`` transports as your application set them, without redaction.

The Journal Connection
----------------------

The journal uses its own connection, so that journal writes never join your
business transactions. The connection that the bundle derives
(``journal.connection: auto``) has no logging and no profiling, because the
parameters of its inserts contain payloads and handler results, no persistent
connection, which could share a server session with your business
connection, and no read replicas. If you configure the connection yourself,
set ``logging: false`` and ``profiling: false`` on it.

The logs of the bundle name exception classes, not exception texts with
data. ``messenger:insight:doctor`` prints no DSN, credential or exception
text, and it is no security boundary: a warning never replaces a rule that
the bundle enforces at runtime.

Your Responsibilities
---------------------

* Protect the backend with your firewall and give users only the roles they
  need.
* Replace ``NullDataRedactor`` with a redactor that applies your privacy
  rules, before you enable the capture of payloads or handler results.
* Set retention periods that match your obligations, and run
  ``messenger:insight:prune`` daily.
* Separate tenants and producers of different trust by transports.
* Build the ``ActionContext`` of your own calls from a trusted source.
