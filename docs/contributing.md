# Contributing

Thank you for your interest in Calendify Core. Bug reports, documentation fixes and pull requests are welcome. Follow
the [code of conduct](https://github.com/momentful-io/.github/blob/main/CODE_OF_CONDUCT.md) of Momentful I/O. Report security problems privately as described in the
[security policy](https://github.com/momentful-io/.github/blob/main/SECURITY.md). The [general contributing guidelines](https://github.com/momentful-io/.github/blob/main/CONTRIBUTING.md) of Momentful I/O,
for example on the use of AI tools, also apply; this guide adds the details of Calendify Core.

Calendify Core is an experimental alpha. Public interfaces, configuration and the database schema can still change. For
a larger change, open an issue first so that we can agree on the direction.

## Contribution terms

By submitting a contribution, you license it under the [Mozilla Public License 2.0 (MPL-2.0)](../LICENSE), the license
of this project, and confirm that you have the right to do so. You keep the copyright of your contribution. No
contributor license agreement is required.

## Development setup

You need PHP 8.4 or later with the extensions listed in [composer.json](../composer.json), and Composer 2. The media
tests also need GD with JPEG and WebP support and EXIF, and the CAPTCHA tests need `pdo_sqlite`.

```sh
composer install
composer quality
```

| Command | Purpose |
|---|---|
| `composer test` | Unit tests |
| `composer test:architecture` | Architecture and public-signature rules |
| `composer analyse` | PHPStan, level 8, for source, configuration, migrations, tests and examples |
| `composer design` | PHPMD and architecture rules |
| `composer format-check` / `composer format` | Code style: PER-CS 3.0 with the project rules in `.php-cs-fixer.dist.php` |
| `composer quality` | All of the above, Composer validation and the dependency audit |
| `composer ci` | The database-free subset that GitHub Actions runs |

While you work, run one test class or method, for example `vendor/bin/phpunit --filter PublicationTextTest`.

Calendify Core is self-contained. Tests test only the parts that exist at runtime: `src/`, `config/`, `resources/` and
`migrations/`. They do not read `docs/` or `examples/`, other projects or directories outside the package, and they
do not access websites. Their own fixtures, temporary directories for private storage and the disposable SQL server
are the only other things that they use.

## SQL integration tests

The integration tests need a disposable MariaDB 11.4 or MySQL 8.4 server at `127.0.0.1:3306` with a `root` account
without password and permission to create and drop databases. PHP needs `pdo_mysql`, and `pcntl` for the tests that
start concurrent processes. The tests create and drop only schemas named `calendify_test_*` (see
[SyntheticDatabase](../tests/Fixtures/Shared/SyntheticDatabase.php)). Never point the tests at a database with real
data. Run only one SQL test process at a time.

For example, with Docker:

```sh
docker run --rm -d --name calendify-test-sql -p 127.0.0.1:3306:3306 \
    -e MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=1 mariadb:11.4
```

The tests refuse to run without the explicit guard variable:

```sh
CALENDIFY_TEST_SQL=1 composer test:sql
CALENDIFY_TEST_SQL=1 vendor/bin/phpunit --testsuite integration --filter MembershipTest
CALENDIFY_TEST_SQL=1 composer release:sql   # one PHP process per test class, lower memory use
```

`CALENDIFY_SYNTHETIC_CLASSIFICATION_CACHE=disabled|on_write|rebuild_only` selects the preparation cache mode of the
test fixtures. The default is `rebuild_only`.

## Test a local change in an application

Use a Composer path repository in a separate application:

```sh
composer config repositories.calendify '{"type":"path","url":"/absolute/path/to/calendify-core","options":{"versions":{"calendify/core":"0.0.1"}}}'
composer require calendify/core:0.0.1
```

## Code rules

- Read the [architecture](architecture.md) before you change a capability.
- Public interfaces and DTOs go into `src/Api`, plugin contracts into `src/Extension/Contract`, host ports into
  `src/Integration/Contract`. Rules, workflows, SQL and adapters stay private in their module under `src/Module`.
- Use constructor injection and typed policy objects. Keep SQL and parameter binding in the module's `Persistence`
  directory. Do not add runtime service locators, generic repositories or workflow frameworks.
- Each service has one definition. `config/services.php` loads the service files and holds every load condition:
  `config/services/core/<area>.php` for public and configured services, `features/<capability>.php` for optional
  capabilities, `http/<area>.php` for REST adapters and `internal/<area>.php` for private building blocks.
- Declare the OpenAPI documentation of a REST operation on its resource: operation-specific text and parameters in
  `openapi:`, shared building blocks by name in `extraProperties: ['documentation' => [...]]`. The shared blocks are
  defined once in [OperationCatalog](../src/Shared/Http/Documentation/OperationCatalog.php).
- The minimum version of each direct dependency in `composer.json` is the version that the release was tested with.
  `conflict` excludes known-defective or vulnerable versions of indirect dependencies. PHP has no upper limit; other
  dependencies allow every later minor version of a tested major version (`^`). Add a new major version when the
  tests pass with it.
- Keep lock order, aggregate versions, persisted identities and temporal semantics when you reorganize code.
- Write behavior tests for changed boundaries. Use synthetic data only: no credentials, real records or uploads.
- Documentation is English and refers only to files in this repository or to public dependency documentation.

## Pull requests

- Keep a pull request focused on one change.
- `composer quality` must pass. Run the SQL integration tests when you change persistence or a workflow.
- Name changes to the public API, configuration or schema in the pull request description. The maintainer collects
  them in the release notes.
- GitHub Actions runs `composer ci` on PHP 8.4 and 8.5. Two more jobs run the unit and architecture tests with the
  lowest dependency versions that `composer.json` allows, and with the newest ones on the newest PHP version; the
  newest-version job also runs PHPStan. The workflow also runs every week.

## Release qualification (maintainers)

Before a release, run `composer quality` and all SQL integration tests on these profiles: PHP 8.4 with MariaDB 11.4,
PHP 8.5 with MySQL 8.4, and the minimum PHP 8.4.1 with MariaDB 11.4. Then install the package archive into a new,
empty Symfony application and boot the bundle with and without the REST API. Record the exact versions. Update the version in `resources/product.json`, tag `vX.Y.Z` and publish a GitHub release with the release
notes: the changes, the incompatible changes and the known limitations. The repository has no changelog file.
