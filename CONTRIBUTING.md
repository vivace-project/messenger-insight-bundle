# Contributing

Thank you for helping to improve Vivace.

## Where to contribute

`vivace-project/messenger-insight-bundle` is developed in this repository; its issues and pull requests belong here. The core packages (`admin-bundle`, `admin-orm-bundle`, `block-bundle`, `exporter`, `form-extensions`, `twig-extensions`) are developed in [vivace-project/core](https://github.com/vivace-project/core). How decisions are made is described in the [governance of the Vivace project](https://github.com/vivace-project/core/blob/main/GOVERNANCE.md).

## Branches and versions

`main` holds the next minor release. Maintenance branches (`1.4`, ...) exist only for supported release lines; bug fixes target the oldest supported branch they apply to and are merged upwards. This package follows Semantic Versioning: bug fixes in patch releases, compatible features in minor releases, breaking changes only in major releases. It is released on its own schedule, independent of the core packages; `composer.json` states which core versions it supports.

## Pull requests

Keep a pull request focused on one change and include tests. Before you push, run the checks CI runs on every pull request:

```bash
composer install
vendor/bin/phpunit
vendor/bin/phpstan analyse
php-cs-fixer fix --dry-run --diff
```

php-cs-fixer is not a Composer dependency of this package; install it globally or use its PHAR.

Commit messages follow the Symfony convention without a component prefix, because the bundle is a single package: a capitalized, imperative sentence without a trailing period, for example `Keep the sidebar state after a reload`. After a blank line, the body explains why, in plain text wrapped at 72 characters, without Markdown headings. The pull request title is the subject of the commit.

Breaking changes need an RFC first, see the governance.

References such as `[tech-decisions/TD-089]` in the code and `[test-plan/TM-63]` in the tests point to the decision register and the test plan the maintainers keep outside this repository; keep them when you change the code, the maintainers update the register.

## Test suites

`vendor/bin/phpunit` runs the suites `unit`, `integration`, `process` and `web`. They need no service: the journal of the test application is an SQLite file below `var/`, and the process tests start real worker processes (PHP extensions `pcntl` and `posix`). The other suites run in CI as jobs of their own, see `.github/workflows/ci.yml`.

`server` checks the journal on MySQL 8.4 and MariaDB 10.11, with `pdo_mysql` and with `mysqli`. The tests drop and create tables, so the test application only accepts a throwaway database whose name starts with `mi_test_` and is named in `MI_DB_CHECK_OWNED_DATABASE`:

```bash
docker run --rm -d --name mi-test-mysql -p 3306:3306 -e MYSQL_ROOT_PASSWORD=test -e MYSQL_DATABASE=mi_test_local mysql:8.4
MI_TEST_DATABASE_URL='mysql://root:test@127.0.0.1:3306/mi_test_local?serverVersion=8.4.0&charset=utf8mb4' \
    MI_DB_CHECK_OWNED_DATABASE=mi_test_local \
    vendor/bin/phpunit --testsuite server,integration,process,web
```

`broker` checks the transports and the scheduler with Redis and RabbitMQ (PHP extensions `redis` and `amqp`):

```bash
docker run --rm -d --name mi-test-redis -p 6379:6379 redis:7.4
docker run --rm -d --name mi-test-rabbitmq -p 5672:5672 rabbitmq:4.1
MI_TEST_REDIS_DSN='redis://127.0.0.1:6379' MI_TEST_AMQP_DSN='amqp://guest:guest@127.0.0.1:5672/%2f' \
    vendor/bin/phpunit --testsuite broker
```

`without-scheduler`, `without-openspout` and `without-admin` check an installation without `symfony/scheduler`, without `openspout/openspout` and without the backend. They run after `composer remove --dev` of these packages, best in a copy of your checkout, because the command changes `composer.json`; the job `installation` of the CI workflow lists the packages and the commands.

## Trying a change in an application

To try a change in an application before it is released, link your checkout into the application with the [Vivace CLI](https://docs.vivace-project.org/cli/). The CLI expects the checkout in a directory named `messenger-insight-bundle` of your workspace, next to the other Vivace repositories you work on:

```bash
vivace dev:link messenger-insight-bundle --workspace=~/Projects/vivace
vivace dev:unlink
```

The application then uses your checkout in place of the release, without a change to its `composer.json` or `composer.lock`, and `dev:unlink` switches back. [The development mode](https://docs.vivace-project.org/cli/stable/development-mode.html) explains the details.

## File headers

New PHP files start with:

```php
/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */
```

php-cs-fixer adds and checks it.

## Security

Report vulnerabilities privately, see [.github/SECURITY.md](.github/SECURITY.md).
