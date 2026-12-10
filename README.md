# vivace-project/messenger-insight-bundle

Observability, journal and safe administration for Symfony Messenger.

The bundle records every execution of a message handler in a journal of your database: which message ran, on which
transport and worker, how long it waited and ran, whether it succeeded, was retried or failed, and how retries and
nested messages belong together. An optional backend in the Vivace admin lists, filters, exports and summarizes the
executions, shows transports, failure transports, workers and schedules, and lets authorized users retry or remove
failed messages, pause schedules and trigger them by hand. The bundle uses only Messenger's public extension points and
never blocks your message processing.

`vivace-project/messenger-insight-bundle` is part of [Vivace](https://vivace-project.org/), a lean, independent open-source ecosystem for Symfony, built from selected Sonata components and maintained for the long term. It is not one of the core packages: it has its own repository, its own issues and its own releases.

The bundle is released as 0.9: the journal, the commands and the developer API are complete, while the backend, and
its dashboard in particular, may still change before 1.0.

## Requirements

PHP 8.4.1 or newer, Symfony 8.2 or newer with `symfony/messenger` and `symfony/http-kernel` 8.2.1 or newer, Doctrine
DBAL 4.3, Doctrine ORM 3.8 and DoctrineBundle 3.1 or newer, and MySQL 8.4 LTS or MariaDB 10.11 or newer for the
journal. Symfony 8.2.1 is the lowest version because `symfony/messenger` 8.2.0 reports an error whose code is not an
integer, such as a PDO exception, from an executor process of `messenger:consume --concurrency` incompletely and stops
the worker.

The backend is optional and needs the Vivace admin (`vivace-project/admin-orm-bundle`) with
`vivace-project/adminlte-theme-bundle`. `symfony/scheduler` adds the scheduler integration, `openspout/openspout` the
XLSX export.

## Installation

```bash
composer require vivace-project/messenger-insight-bundle
```

If Symfony Flex does not register the bundle, add it to `config/bundles.php`:

```php
return [
    // ...
    Vivace\MessengerInsightBundle\VivaceMessengerInsightBundle::class => ['all' => true],
];
```

The bundle needs a migration of its three tables, a cache and a lock store, and for the backend its routes and roles;
the [installation chapter](doc/getting_started/installation.rst) explains each step.

## Documentation

Read the documentation at [docs.vivace-project.org](https://docs.vivace-project.org/messenger-insight-bundle/) or in
[`doc/`](doc/index.rst).

## Contributing and security

Issues and pull requests are welcome in this repository, see [CONTRIBUTING.md](CONTRIBUTING.md). Please report security issues privately, see [.github/SECURITY.md](.github/SECURITY.md).

## License

Released under the MIT License, see [LICENSE](LICENSE): Copyright (c) 2026 [Byteworks GmbH](https://byteworks.ch).
