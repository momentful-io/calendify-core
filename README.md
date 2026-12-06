<p align="center">
  <a href="https://calendify.org/">
    <img src="docs/assets/logo/calendify.svg" alt="Calendify logo" width="64">
  </a>
</p>

# Calendify Core

[![CI](https://github.com/momentful-io/calendify-core/actions/workflows/ci.yml/badge.svg)](https://github.com/momentful-io/calendify-core/actions/workflows/ci.yml)
[![Latest version](https://img.shields.io/packagist/v/calendify/core)](https://packagist.org/packages/calendify/core)
[![PHP version](https://img.shields.io/packagist/dependency-v/calendify/core/php)](https://packagist.org/packages/calendify/core)
[![License: MPL-2.0](https://img.shields.io/badge/license-MPL--2.0-blue)](LICENSE)

Calendify Core is a Symfony bundle for creating and publishing temporal content such as calendars and events, schedules and sessions, and
programmes and their entries. It owns the domain model, authorization, time evaluation and persistence. Applications
use it through a PHP Library API or an optional REST API.

> [!WARNING]
> **Experimental alpha.** Until 0.1.0, interfaces, configuration and the database schema can change in any release,
> without backward compatibility. There is no upgrade path between 0.0.x releases. We recommend that you do not use
> 0.0.x releases in production. Read the [project status](#project-status) before you install it.

## About

Calendify is the publishing platform of [Momentful I/O](https://momentful.io/mission/), a FOSS initiative 
that develops open infrastructure and free software for temporal content: information that is organized around time,
such as events, schedules and programmes. The principle is "publish once, reuse everywhere". Publishers maintain their
temporal content in one place, people consume it, and other applications reuse it.

The calendar community [calendify.com](https://calendify.com), in use since 2020, shows the kind of application 
that you can build with Calendify Core. Calendify Core was developed to cover the functional scope of that platform, 
and it provides further capabilities.

## Features

- **Six built-in constructions** on one publishing model: calendars with events, schedules with sessions, and
  programmes with entries that each person can start on a date of their choice.
- **Time rules:** fixed dates and times, recurrence rules and relative times, evaluated in the viewer's time zone with
  current IANA time-zone data.
- **Personal use:** favorites, programme runs, a personal stream and private feeds.
- **Exports:** iCalendar, RSS and Atom. You can add your own formats through extension points.
- **Accounts and authorization:** native accounts, roles with scoped grants, integration client credentials, optional
  social sign-in and account erasure. 
- **Discovery, media and import:** catalogue search, media custody and an import protocol with stable external
  identities.
- **Extension points** for content types, time providers, export formats and importers.
- **Doctrine DBAL** persistence on relational databases like MariaDB or MySQL. Doctrine ORM is not required.

## Requirements

- PHP 8.4 or later with the extensions `intl`, `mbstring`, `pdo_mysql`, `sodium` and `xmlwriter`
- Symfony 7.4, or Symfony 8.2 or later
- MariaDB 11.4 or MySQL 8.4 with InnoDB and `utf8mb4`
- Optional REST API: API Platform 4.4 or later (4.x or 5.x), Symfony SecurityBundle and Symfony Serializer
- Optional media and CAPTCHA: `gd`, `exif` for JPEG orientation, and `pdo_sqlite` for the supplied CAPTCHA store

## Installation

```sh
composer require calendify/core
```

Composer writes the constraint `^0.0.1`, which accepts only 0.0.1. Each 0.0.x release can break compatibility, so you
upgrade on purpose.

Symfony Flex registers the bundle automatically. Without Flex, add it to `config/bundles.php`:

```php
return [
    // ...
    Calendify\Core\CalendifyCoreBundle::class => ['all' => true],
];
```

Core uses its own DBAL connection; it does not need DoctrineBundle. Set the database URL and a secret key for the
calendar reader in your environment, for example in `.env.local`:

```sh
CALENDIFY_DATABASE_URL="mysql://user:password@127.0.0.1:3306/calendify"
# 32 to 128 random characters, for example from: php -r 'echo bin2hex(random_bytes(32));'
CALENDIFY_CALENDAR_CURSOR_KEY="<your secret key>"
```

Enable the calendar reader, which the usage examples below use:

```yaml
# config/packages/calendify_core.yaml
calendify_core:
    calendar_reader:
        enabled: true
        cursor_key: '%env(CALENDIFY_CALENDAR_CURSOR_KEY)%'
```

Create an empty database, then install the schema. Registering the bundle never changes your database.

```sh
php bin/console calendify:setup install
```

The [installation guide](docs/installation.md) explains accounts, the REST API, media, exports, social sign-in and the
other optional capabilities.

## Usage

### Library API (PHP)

This script prints the first public calendar, its upcoming events and the details of the first event. Save it as
`bin/calendar.php` in your Symfony application, in which Calendify Core is installed and configured as shown above, and
run `php bin/calendar.php`. It assumes that the database contains a public calendar with upcoming events.

```php
<?php

use App\Kernel;
use Calendify\Core\Api\CalendifyApi;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Extension\Builtin\Type\CalendarType;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__) . '/vendor/autoload.php';
(new Dotenv())->bootEnv(dirname(__DIR__) . '/.env');
$kernel = new Kernel($_SERVER['APP_ENV'], (bool) $_SERVER['APP_DEBUG']);
$kernel->boot();
$api = $kernel->getContainer()->get(CalendifyApi::class);

// The first public calendar (null = anonymous user)
$calendar = $api->collections->list(null, new CatalogueQuery(type: CalendarType::KEY))->items[0];
echo $calendar->title, PHP_EOL;

// Its upcoming events (null = anonymous user)
$events = $api->occurrences->read(null, $calendar->id, OccurrenceQuery::upcoming(new DateTimeImmutable()))->items;
foreach ($events as $event) {
    echo $event->time->startUtc ?? $event->time->startDate, '  ', $event->publication->title, PHP_EOL;
}

// The first event, read on its own
$entry = $api->entries->get(null, $events[0]->publication->id);
echo $entry->title, PHP_EOL, $entry->summary, PHP_EOL;
```

In your own services, Symfony injects `CalendifyApi` (or a single interface such as `EntryApiInterface`) through the
constructor; no kernel code is needed there. Writing works the same way with a signed-in account; see
[Getting started](docs/index.md).

### REST API

With the optional REST API enabled (see the [installation guide](docs/installation.md#rest-api)), the same
operations are available over HTTP. The example runs in a shell and uses `jq` to read the token from the JSON
response; replace the values in angle brackets:

```sh
BASE='https://calendar.example/api/v1'   # your host and the configured API prefix

# 1. Read the events of a public calendar (no account needed)
curl -H 'Accept: application/json' \
  "$BASE/collections/<calendar-uuid>/occurrences?dateFrom=2027-03-01&dateUntil=2027-04-01&timezone=Europe/Berlin"

# 2. Sign in (requires api.human_sessions: true). The JSON response contains the access_token.
ACCESS_TOKEN=$(curl -s -X POST "$BASE/sessions" \
  -H 'Content-Type: application/json' \
  -d '{"identifier":"<username>","password":"<password>"}' | jq -r .access_token)

# 3. Read the entry. Its ETag response header identifies the current version.
ETAG=$(curl -s -o /dev/null -D - "$BASE/entries/<entry-uuid>" \
  -H "Authorization: Bearer $ACCESS_TOKEN" -H 'Accept: application/json' \
  | awk 'tolower($1) == "etag:" { print $2 }' | tr -d '\r')

# 4. Rename the entry. The request fails with 412 if the entry changed after step 3.
curl -X PATCH "$BASE/entries/<entry-uuid>" \
  -H "Authorization: Bearer $ACCESS_TOKEN" \
  -H "If-Match: $ETAG" \
  -H 'Content-Type: application/json' \
  -d '{"title":"New title"}'
```

An identifier, a cached result or a preview never grants access. 
Use the public operations only and do not read the Core tables.

## Documentation

| Guide | Content |
|---|---|
| [Getting started](docs/index.md) | Concepts, first read and first write |
| [Installation and operation](docs/installation.md) | Configuration, optional capabilities, console commands, maintenance |
| [Library API](docs/library-api.md) | Capabilities, identities, versions and failures |
| [REST API](docs/rest-api.md) | Authentication, resources, conditional requests and errors |
| [Extensions](docs/extensions.md) | Content types, time providers, export formats, importers and host ports |
| [Error codes](docs/failure-codes.md) | Failure kinds, public error codes and detail codes |
| [Architecture](docs/architecture.md) | Source layout and internal rules, for contributors |
| [Extension examples](docs/extensions.md#examples) | Build and try a custom entry type, collection type or export format |

## Project status

Calendify Core is an **experimental alpha**.

- **No compatibility promise before 0.1.0.** Interfaces, configuration and the database schema can change in any 0.0.x
  release. There is no upgrade path between 0.0.x releases: install each release into a new database. 
- **Newer PHP and Symfony versions.** Core sets no upper limit for PHP and allows every Symfony 8 version. A 
  CI run tests the newest allowed versions, so that problems with new releases show early. A new Symfony major
  version is added when the tests pass with it.
- **Not proven in practice.** The tests use synthetic data on the supported PHP and database versions. The software has
  not widely been used in production yet.
- **Performance.** Broad searches and some mixed-load reads can be slow. The database statement timeout is a safety
  limit, not a response-time guarantee. 
- **Security.** Core checks authorization for every operation. Full OWASP ASVS Level 2 conformance is not claimed;
  password-only sign-in does not meet ASVS 5.0.0 V6.3.3, and Core supplies no multi-factor authentication.
- **Host responsibilities.** TLS, firewall, mail delivery, social-provider credentials, backups, logs and private
  storage belong to the host application. See [security responsibilities](docs/installation.md#security-responsibilities).

From 0.1.0, an incompatible change increases the minor version (for example 0.1 to 0.2), and patch releases stay
compatible.

## Contributing

Bug reports and pull requests are welcome. Read the [contributing guide](docs/contributing.md) and follow the
[code of conduct](https://github.com/momentful-io/.github/blob/main/CODE_OF_CONDUCT.md). Use synthetic data only: do not attach credentials, tokens, personal data or
database dumps to an issue or in tests. 

## Security

Do not report vulnerabilities in public issues. Report them privately to the maintainers, as described in the
[security policy of Momentful I/O](https://github.com/momentful-io/.github/blob/main/SECURITY.md). Only the latest 0.0.x release receives security fixes.

## License

Copyright © 2026 Yoveno GmbH and contributors.

Calendify Core is free software, licensed under the
[Mozilla Public License 2.0 (MPL-2.0)](LICENSE). Third-party notices are in [NOTICE.md](NOTICE.md).

Calendify is a registered trademark of Yoveno GmbH. The software license does not
grant rights to the name or the logo. You may use the unmodified Calendify logo to identify Calendify Core in
non-commercial contexts; modified versions and forks use their own name and logo. See the
[name and logo usage terms](BRANDING.md).
