Several Hosts
=============

The defaults of Messenger Insight are made for one host. Its runtime data
lives in cache pools on the local filesystem, and its locks use a local lock
store. When your workers and your web servers run on several hosts, this is
no longer enough:

* The backend of one web host sees only the workers that run on the same
  host, because each host has its own worker registry.
* Every host computes its own statistics snapshots, so expensive queries run
  once per host instead of once per installation.
* A local lock only keeps processes of the same host apart. Two users on two
  web hosts could retry the same failed message at the same time.

The journal itself needs nothing: all hosts write to the same database. This
recipe shares the rest.

What Must Be Shared
-------------------

+---------------------------------------+--------------------------------------------------------------+
| Resource                              | Who uses it                                                  |
+=======================================+==============================================================+
| ``cache.messenger_insight.workers``   | Every consuming process writes its entry; the backend, the   |
| (``workers.cache_pool``)              | blocks and the live view read all of them.                   |
+---------------------------------------+--------------------------------------------------------------+
| ``cache.messenger_insight.snapshots`` | Every process that shows statistics: the dashboard, the      |
|                                       | statistics page, the blocks and the live view.               |
+---------------------------------------+--------------------------------------------------------------+
| the lock store (``locking.store``)    | The administrative actions, pause, resume, trigger, prune,   |
|                                       | the index of the worker registry and the recomputation of    |
|                                       | the statistics.                                              |
+---------------------------------------+--------------------------------------------------------------+
| ``cache.messenger_insight.reports``   | Only a worker started with ``--concurrency`` and its         |
| (``tracking.report_cache_pool``)      | executors. They always run on the same host, so a filesystem |
|                                       | pool works when they share its directory; a shared pool      |
|                                       | works as well.                                               |
+---------------------------------------+--------------------------------------------------------------+

Sharing the Cache Pools
-----------------------

Configure the pools of the bundle with a shared adapter, for example Redis.
A pool that you define in your configuration replaces the adapter that the
bundle sets by default:

.. code-block:: yaml

    # config/packages/cache.yaml
    framework:
        cache:
            # the same value on every host of this installation
            prefix_seed: 'acme/shop/prod'
            default_redis_provider: '%env(REDIS_URL)%'
            pools:
                cache.messenger_insight.workers:
                    adapter: cache.adapter.redis
                cache.messenger_insight.snapshots:
                    adapter: cache.adapter.redis
                cache.messenger_insight.reports:
                    adapter: cache.adapter.redis

Set ``prefix_seed`` explicitly. The cache namespace of a pool is derived from
it, and its default contains the project directory: hosts that deploy into
different directories would otherwise write into different namespaces and
never see each other's workers. If you use a pool of your own instead, set
``workers.cache_pool`` and ``tracking.report_cache_pool`` to its service id.

Statistics snapshots are bound to the project directory and the environment
as well. Hosts that deploy into different directories still work correctly,
but compute their own snapshots.

Sharing the Lock Store
----------------------

Give the bundle a lock store that every host reaches. You can use the default
lock resource of your application, or a named resource only for the bundle:

.. code-block:: yaml

    # config/packages/lock.yaml
    framework:
        lock:
            insight: '%env(INSIGHT_LOCK_DSN)%'

.. code-block:: yaml

    # config/packages/vivace_messenger_insight.yaml
    vivace_messenger_insight:
        locking:
            store: insight

All locks of the bundle live in one namespace, ``locking.namespace``. By
default it is the class name of the compiled container, which is the same on
every host of one installation. When several installations share one lock
store, for example staging and production on the same Redis server, give each
installation its own namespace.

``FlockStore`` and ``SemaphoreStore`` lock on one host only. The doctor warns
about them; they are fine for a single host.

Operation Timeouts for Expiring Stores
--------------------------------------

Most shared stores expire: a Redis or database lock is lost when its lease
runs out, for example while a process is blocked in a slow network call. An
administrative action could then continue without its lock while another one
starts. The bundle therefore allows actions on an expiring store only when
every single step between two confirmations of the lock is shorter than the
lease (``locking.lease``, 30 seconds by default). It cannot measure the
duration of a native transport operation, so you declare it:

.. code-block:: yaml

    # config/packages/vivace_messenger_insight.yaml
    vivace_messenger_insight:
        locking:
            store: insight
            lease: 30
        transports:
            overrides:
                async:
                    operation_timeout: 10
                failed:
                    operation_timeout: 10

The rules:

* A retry or remove needs an ``operation_timeout`` for its source transport
  and for every transport it sends to; the sum of the target transports must
  stay below the lease as well.
* A manual scheduler trigger needs an ``operation_timeout`` for every target
  transport.
* Retry, remove, pause, resume, trigger and prune also check the time
  budgets of the journal connection: ``journal.timeouts.connect`` plus
  ``journal.timeouts.read`` (7 seconds by default) must stay below the lease.

Without these declarations, the actions stay disabled with the reason
``lease_not_safe``; the backend shows them as disabled, and the doctor lists
them.

.. caution::

    ``operation_timeout`` is a promise of your application, not a setting
    that the bundle enforces. Make sure that the timeouts of your transports
    really end every operation within this time, for example the connect and
    read timeouts of a Redis or Doctrine transport and the confirm timeout of
    an AMQP transport. If a blocking operation still outlasts the lease, the
    action stops without acknowledging anything; when this happens during a
    send, it reports ``unknown`` with ``duplicate_possible``. Such a result is
    never repeated automatically.

Clocks and Checks
-----------------

Wait times and queue latencies compare times of different processes, often
on different hosts: a message is dispatched on a web host and received on a
worker host. Keep the clocks of your hosts synchronized, otherwise these
values are wrong or stay empty.

Run the doctor on every kind of host after a deployment:

.. code-block:: terminal

    $ php bin/console messenger:insight:doctor

The doctor probes the cache pools and the lock store from the host it runs
on. A passing probe proves that this host reaches them; it cannot prove that
the other hosts reach the same pools and the same store.
:doc:`Limitations and Operation </reference/limitations>` lists further
notes on operation.
