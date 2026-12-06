# Installation and operation

> Calendify Core 0.0.x is an experimental alpha. Until 0.1.0, interfaces, configuration and the database schema may
> change without backward compatibility. It is recommended to install each 0.0.x release into a new database, and 
> not to use 0.0.x releases in production.

## Requirements

- PHP 8.4 or later with the extensions listed in [composer.json](../composer.json)
- Symfony 7.4, or Symfony 8.2 or later
- MariaDB 11.4 or MySQL 8.4 with InnoDB and `utf8mb4`

Core uses its own Doctrine DBAL connection. Doctrine ORM and DoctrineBundle are not necessary.

## Install the package

```sh
composer require calendify/core
composer check-platform-reqs
```

Symfony Flex registers the bundle. Without Flex, add it to `config/bundles.php`:

```php
return [
    Symfony\Bundle\FrameworkBundle\FrameworkBundle::class => ['all' => true],
    Calendify\Core\CalendifyCoreBundle::class => ['all' => true],
];
```

## Configure the bundle

Put the configuration under the key `calendify_core` in your application's `config/packages/` directory, in PHP or
YAML. Supply secrets through your usual mechanism, for example environment variables:

```php
// config/packages/calendify.php
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->extension('calendify_core', [
        'database_url' => '%env(CALENDIFY_DATABASE_URL)%',
        'default_locale' => 'en',
        'calendar_reader' => [
            'enabled' => true,
            'cursor_key' => '%env(CALENDIFY_CALENDAR_CURSOR_KEY)%',
        ],
    ]);
};
```

`database_url` defaults to `%env(CALENDIFY_DATABASE_URL)%`, so setting that environment variable is enough.
[config/definition.php](../config/definition.php) defines all options with their types, defaults and validation.
`php bin/console calendify:configuration show` displays the effective values without secrets. Core does not load a
`.env` file itself. The bundle converts the options into immutable policy objects, for example `ReadLimits`,
`ReadPolicy`, `ExportPolicy`, `MediaPolicy` and `RetentionPolicy`. Your own services can inject these objects through
their public aliases. After a configuration change, rebuild the container and restart your workers.

`database_statement_timeout_ms` sets the database statement timeout (default 5000, 0 disables it). It is a safety limit,
not a response-time guarantee.

## Install the schema

Create an empty database with schema privileges, then run:

```sh
php bin/console calendify:setup install
php bin/console calendify:time-data status
php bin/console calendify:freshness status
```

Registering the bundle never changes the database. `calendify:setup install` is explicit and you can run it again, for
example after you change the role configuration. Keep database credentials, cursor and signing keys and the private
directories outside publicly served directories. Use separate credentials and directories for unrelated applications.

## Optional capabilities

Each capability is off until you enable it. When a capability is off, its facets in `CalendifyApi` are `null`, and
Core does not need its host services.

| Capability | Configuration | What the host supplies |
|---|---|---|
| Native accounts | `accounts.enabled` | A protected `security_directory`, a limiter key and a dummy password hash from the configured password hasher. The host owns cookie and session transport. |
| Registration, password recovery, identity changes | The account options for these workflows | A service for `Integration\Contract\IdentityAccess\ConfirmationDelivery` that sends messages after commit |
| CAPTCHA | The account CAPTCHA options | A private writable directory and the `pdo_sqlite` extension for the supplied image CAPTCHA, or own adapters for the `Integration/Contract` ports |
| Social sign-in | `accounts.social.providers` | Provider credentials and redirect URIs, and the OAuth packages (see [social providers](extensions.md#social-providers)) |
| Media | `media.enabled`, `original_directory` | A protected directory outside the project, cache, log and security directories; GD and EXIF |
| Calendar and personal readers | `calendar_reader`, `personal_stream_reader` | A strong cursor key for each reader. Personal reads always use the current signed-in account. |
| Exports and private feeds | `exports` | A tagged `Extension\Contract\Export\PublicationFormatter`, for example the supplied `CalendarFormatter` with your canonical links |
| Account erasure | `erasure` | A separate durable directory, and a cleanup participant for every host store with account data |
| Integration credentials | `client_credentials` | A maximum token lifetime |

If an enabled capability needs a host service that is missing, the container does not compile, and Symfony names the
missing service. Some problems show only when the capability is used: for example, a Library export in a format that no
formatter supplies fails with `export.invalid_request`, and two formatters with the same format key fail with
`export.duplicate_format`. Do not bind empty implementations to silence such errors; disable the capability instead.

## REST API

The REST API is optional. Install API Platform's Symfony integration, Symfony SecurityBundle and Symfony Serializer, and
register their bundles. Then enable the API and import the routes:

```php
// config/routes.php
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

return static function (RoutingConfigurator $routes): void {
    $routes->import('.', 'api_platform');
    $routes->import('.', 'calendify_api');
};
```

```php
$container->extension('calendify_core', ['api' => [
    'enabled' => true,
    'prefix' => '/api/v1',
    'human_sessions' => false,
    'security_directory' => '%env(CALENDIFY_SECURITY_DIRECTORY)%',
    'limiter_key' => '%env(CALENDIFY_SECURITY_KEY)%',
    'issuer' => '%env(CALENDIFY_JWT_ISSUER)%',
    'audience' => '%env(CALENDIFY_JWT_AUDIENCE)%',
    'current_key_id' => 'primary',
    'signing_key' => '%env(base64:CALENDIFY_JWT_PRIVATE)%',
    'public_keys' => ['primary' => '%env(base64:CALENDIFY_JWT_PUBLIC)%'],
]]);
```

Configure a firewall for the Core routes with the authenticator service `calendify.api.bearer_authenticator`. Core does
not install a firewall. `human_sessions: true` lets people sign in through the API; it requires native accounts.

Core coexists with your own API Platform resources. It handles only its own routed resources under its prefix and does
not change your clock, Twig namespaces, other resources, OpenAPI dialect or framework routes. Your application chooses
the API Platform response formats and the HTML documentation. Serving admission applies to routes whose names begin
with `calendify_`; if your own controllers serve Core data, add their route-name prefixes to
`serving_admission.route_prefixes`. The [REST API guide](rest-api.md) describes the operations.

## Read windows

`read_limits` controls how many days an ordinary read can span:

```yaml
# config/packages/calendify_core.yaml
calendify_core:
    read_limits:
        max_window_days: 730      # default 366
        default_window_days: 90   # default 90
```

Days are civil days of the viewer: the start date is included, the end date is not. If a request does not supply
dates, Core uses `default_window_days`, limited to `max_window_days`. Explicit dates must fit into `max_window_days`.
The same limit applies to calendar, personal-stream, programme-run, catalogue and series reads, their REST operations
and the preparation maintenance commands. Wider windows cost more work, so choose the limit for your workload.

In your own code, inject `ReadLimits` and call `$limits->upcoming($clock->now(), $timezone, $locale)` to get the same
default window as REST. When you create a `ViewerWindow` wider than 366 days, pass `$limits->maxWindowDays`. Exports
have their own limits (below); `read_limits` does not shorten an export.

## Export limits

Supplied formats have these default item limits: iCalendar 1000 for calendars and 1500 for other subjects; rolling RSS
and Atom feeds `feed_items` (default 200); RSS and Atom with explicit dates have no count limit. Other installed formats
use `exports.additional_format_items` (default 1000; `null` removes the limit). Entries in `exports.limits` for an exact
format and type, or for a format's `default`, take precedence.

When a complete export exceeds its limit, Core refuses it with `export.limit_exceeded` before formatting. Core never
truncates an export. Date horizons and other work limits still apply without a count limit.

## Roles

Without `access.roles`, Core uses four built-in roles. If you set `access.roles`, your map **replaces** the built-in map
completely. Keep all four keys with their actions as long as you use their workflows; `calendify.administrator` must
keep `roles.manage`. A role definition grants nothing; grants are separate.

| Role | Actions | Use |
|---|---|---|
| `calendify.administrator` | `roles.manage`, `moderation.hold`, `moderation.release`, `moderation.status`, `category.manage` | First administrator; role, moderation and category administration |
| `calendify.provider` | `publisher.create` | Granted at setup or after a provider-role request; allows creating publishers |
| `calendify.publisher_owner` | `publisher.manage`, `publisher.read_private`, `publication.read_private`, `event.create`, `event.manage`, `event.publish`, `event.link.edit`, `event.location.edit`, `event.people.edit`, `location.manage`, `location.use`, `person.manage`, `person.use`, `category.manage`, `category.use`, `event.categories.edit`, `calendar.categories.edit`, `collection.create`, `calendar.manage`, `collection.publish`, `publication.delete`, `publication.status`, `content.import_file`, `media.manage`, `media.use`, `schedule.create_for_event`, `schedule.manage`, `schedule.categories.edit`, `session.create_in_schedule`, `session.manage`, `session.publish`, `session.link.edit`, `session.location.edit`, `session.people.edit`, `session.categories.edit`, `programme.create`, `programme.manage`, `programme.categories.edit`, `entry.create`, `entry.manage`, `entry.publish`, `entry.link.edit`, `entry.location.edit`, `entry.people.edit`, `entry.categories.edit` | Granted automatically to the creator of a publisher, scoped to that publisher |
| `calendify.moderator_inspector` | `moderation.inspect` | Inspection of held content, without moderation changes |

**Actions.** A role is a list of actions. Core checks the actions of
[CoreAction](../src/Api/IdentityAccess/Value/Authority/CoreAction.php), each with a description; installed types add
their own actions through their descriptors, for example `event.create`. `php bin/console calendify:roles actions`
lists all actions of your installation as JSON: Core actions with their description, type actions with the types and
purposes that declare them. A role configuration with an unknown action fails with `roles.unknown_permission`.

`access.default_roles` (default empty) lists the roles that every newly registered account gets. After you change role definitions, run
`calendify:setup install` to apply them, then grant roles with `RoleAssignmentsInterface` or `calendify:roles`. The
[content-type example](../examples/content-type/README.md) and its [complete role map](../examples/content-type/roles.php)
show this sequence for a plugin role.

`provider_role_requests_enabled` (default `true`) and `provider_role_requests_daily_maximum` (default 3, 1 to 100)
control requests for the `calendify.provider` role. They have no relation to OAuth providers.

## Security responsibilities

Core checks the current authorization for every object, field and action. It uses conditional writes, typed input
limits and parameterized SQL. Installed plugins and host services are trusted code with process privileges.

The host application is responsible for TLS, firewall and session configuration, CSRF protection for cookie-based
adapters, secret storage and rotation, proxy trust, file-system and database access, network egress, backups,
monitoring and incident response. Full OWASP ASVS Level 2 conformance is not claimed; password-only sign-in does not
meet ASVS 5.0.0 V6.3.3, and Core supplies no multi-factor authentication.

## Console commands

All commands have `--help`. Commands that grant privileges take their input from the command line, never from a
request.

| Command | Purpose |
|---|---|
| `calendify:setup` | Install the schema and synchronize the roles, claim the first administrator, grant the provider role |
| `calendify:configuration` | Show or validate the effective configuration, without secrets |
| `calendify:time-data` | Show, start or resume a time-data upgrade |
| `calendify:freshness` | Inspect, verify or rebuild the prepared calendar data |
| `calendify:roles`, `calendify:account`, `calendify:clients` | Role grants and the list of known actions, account status, integration accounts and API credentials |
| `calendify:moderation`, `calendify:publication:show`, `calendify:publication:audience` | Moderation and publication administration |
| `calendify:media:purge` | Finish authorized deletions of media originals |
| `calendify:erasure:check`, `calendify:erasure:maintenance` | Erasure checks after a restore, pending cleanup and log retention |
| `calendify:retention`, `calendify:log`, `calendify:diagnostics` | Retention, operation logs and serving health |

## Maintenance

**Time data.** Core records the version of the IANA time-zone database that PHP uses. When it changes, run the time-data
upgrade (`calendify:time-data`). An interrupted upgrade stays visible and can be resumed; Core does not treat
it as complete. Keep PHP's time-zone database and ICU data current. On an older PHP build, the
[timezonedb extension](https://pecl.php.net/package/timezonedb) supplies current IANA rules. Older data can give
different historical offsets.

**Prepared data and read policy.** Core keeps derived data that speeds up calendar reads. With the default policy
`controlled_writes`, supported write operations keep it current; do not edit the database directly. The alternative
`verify_on_read` checks the derived data on each read. Pagination is `live_keyset` by default (`strict_restart` is the
alternative), and the classification cache mode is `on_write` (`rebuild_only` and `disabled` are alternatives).
`calendify:freshness` verifies or rebuilds the derived data for a calendar and date range and returns a receipt. A
scoped rebuild does not clear unrelated maintenance. If you change the policy, stop writes and rebuild.

**Logs.** Core writes operation logs after commit into a private directory with a retention policy. Logs never contain
request bodies, credentials, original media or private SQL values.

**Erasure and media cleanup.** Account erasure and media deletion use durable plans. Keep their private directories
until the operation reports completion. File cleanup can finish after the database transaction. Include your backups
and your own account data in your retention procedure.

**Timeouts.** The statement timeout applies per database connection. A read that reaches it fails as incomplete
(`evaluation.incomplete`); Core does not retry it. The timeout is not a response-time guarantee.
