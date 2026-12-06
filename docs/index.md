# Getting started

> Calendify Core 0.0.x is an experimental alpha. Until 0.1.0, interfaces, configuration and the database schema may
> change without backward compatibility. It is recommended to install each 0.0.x release into a new database, and 
> not to use 0.0.x releases in production.

This document shows the main concepts and a first read and write through the Library API. Install and configure the bundle
first, as described in [installation and operation](installation.md). The [guides](#guides) are for developers who
use the bundle in an application; the architecture and contributing guides are for contributors to Calendify Core.

## Concepts

| Term | Meaning |
|---|---|
| Collection | A container that people follow: a calendar, a schedule or a programme |
| Entry | Content with time: an event, a session or a programme entry. Collections place entries. |
| Publisher | The publishing account that owns collections and entries. A person can act for several publishers. |
| Actor | The authenticated account of the current request (`AuthenticatedAccount`). `null` means an anonymous visitor. |
| Identity | The public UUID of an object (`Api\Value\Identity`). An identity never grants access. |
| Version | The current revision of an object. Every update supplies the version it read; a stale version fails. |
| Occurrence | An evaluated date or time of an entry inside a requested window, in the viewer's time zone. |

Core evaluates permissions for every operation with the current roles and grants. A public calendar does not make its
private entries readable.

## The API facade

Inject `Calendify\Core\Api\CalendifyApi`. Its properties give access to the capabilities, for example `entries`,
`collections`, `occurrences`, `personalStream`, `authentication` and `operations`. You can also inject a single
interface, for example `Api\Publishing\EntryApiInterface`. Optional capabilities are `null` until you enable them in the
configuration. See the [Library API](library-api.md) for the complete list.

## Read a calendar

```php
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Value\Identity;

// $api is the injected CalendifyApi.
$reader = $api->occurrences ?? throw new LogicException('Enable calendify_core.calendar_reader.');

$page = $reader->read(null, Identity::fromString($calendarUuid),
    OccurrenceQuery::upcoming(new DateTimeImmutable(), 'Europe/Lisbon', 'en'));

foreach ($page->items as $occurrence) {
    // Render the occurrence. Escape titles and texts as usual in your templates.
}
// Next page: the same query with `after: $page->nextCursor`. null means that there are no more items.

$entry = $api->entries->get(null, Identity::fromString($eventUuid)); // null if absent or not readable
```

`OccurrenceQuery::upcoming()` selects 90 days from today. To use the default window of your configuration
(`read_limits.default_window_days`), inject `Api\Temporal\Configuration\ReadLimits` and call `$limits->upcoming()`
with the same arguments. In code that you test with a fixed time, use an injected clock, for example Symfony's
`ClockInterface`, instead of `new DateTimeImmutable()`.

## Get the actor

Operations that change data take the actor: the `AuthenticatedAccount` of the person or client of the current request.
Core gives you the actor when it authenticates the request:

- With native accounts, a person signs in with
  `$api->authentication->browserSessions->password($username, $password, new ClientAddress($clientIp))`. The result
  contains the `actor` and a refresh token. On later requests, `browserSessions->refresh()` with that token returns the
  actor again. `ClientAddress` is in `Api\IdentityAccess\Value\Network`.
- In the [REST API](rest-api.md), the bearer token of the request gives the actor.
- A trusted local script, for example a console command, can use
  `$api->operations->installation->existingAdministrator($id)`. Do not use it for HTTP requests.

Core does not make an actor from a UUID or a user name alone, because that would skip the authentication and the
account checks.

## Create an event

```php
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Publication\PublishingState;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Value\Visibility;
use Calendify\Core\Extension\Builtin\Type\EventType;

$publisher = $api->accounts->createManaged($actor, 'Community centre')->id; // or an existing publisher

$created = $api->entries->create($actor, PublicationDraft::forType(
    type: new EventType(),
    publisher: $publisher,
    locale: 'en',
    title: 'Community gathering',
    slug: 'community-gathering',
    visibility: Visibility::Public,
    state: PublishingState::Published,
    time: FixedTimeDefinition::date('2027-03-14'),
));
```

The type selects the payload schema. Core validates the type, the payload and the permission when you create the entry.
To offer only the types that an actor may create, use `PublisherEditingContext::$creatable` from the `editorial`
capability. `Visibility` (`Private`, `Registered`, `Public`) selects the audience, and `PublishingState` (`Draft`,
`Published`, `Archived`) the release state; the defaults are `Private` and `Draft`.

The publisher is the account that owns the entry, usually a managed publisher such as an organization. To create a
publisher, the actor needs `publisher.create` (role `calendify.provider`). The creator automatically gets the role
`calendify.publisher_owner` for the new publisher, which allows creating events. A person can also publish under
their own account (`publisher: $actor->id`), but only with a grant that contains the type's create action, for example
`event.create`, for their own account. Core does not give this grant by default.

## Update an entry

```php
use Calendify\Core\Api\Publishing\Dto\EntryPatch;

$entry = $api->entries->get($actor, $entryId) ?? throw new RuntimeException('Not found');

$revision = $api->entries->update($actor, $entry->id, $entry->version,
    EntryPatch::in('en')->withTitle('New title'));
```

The version identifies the state of the entry that you read. `get`, `create` and `update` return it. Core applies the
update only if the entry still has this version. If somebody changed the entry after your read, the update fails with
`FailureKind::Precondition` and changes nothing, so no change overwrites another one without notice. Read the entry
again and repeat the change. In an editing form, send the version with the form and use it for the update. In the
REST API, the `ETag` and `If-Match` headers carry the version.

A patch changes only the fields that you set. Core checks the field rights and applies the change atomically. Keep
`$revision->version` for the next update.

## Handle failures

Catch `Calendify\Core\Api\Exception\Failure` and handle its `kind()`, one of ten `FailureKind` categories. Use
`publicCode()` for a more specific, safe code. Do not show `getMessage()` to users. The
[Library API](library-api.md#failures) has a complete example; the [error reference](failure-codes.md) lists the codes.

## Guides

- [Installation and operation](installation.md): configuration, optional capabilities, console commands, maintenance
- [Library API](library-api.md): all capabilities, identities, versions, temporal reads and failures
- [REST API](rest-api.md): authentication, resources, conditional requests and error mapping
- [Extensions](extensions.md): content types, time providers, export formats, importers and host ports
- [Error codes](failure-codes.md): failure kinds, public codes and detail codes
- [Architecture](architecture.md): source layout and internal rules, for contributors
- [Contributing](contributing.md): development setup, tests and pull requests
