# Library API

The Library API is the PHP interface of Calendify Core. Inject `Calendify\Core\Api\CalendifyApi` to reach all
capabilities, or inject one interface from `Calendify\Core\Api`, for example `Api\Publishing\EntryApiInterface`. Both
ways are supported and have the same cost. [Getting started](index.md) shows a first read and write.

## Capabilities

| Facet of `CalendifyApi` | Use |
|---|---|
| `entries`, `collections` | Create, read, update and delete entries and collections. Collections also place entries (`attach`, `revise`, `reposition`, `remove`). |
| `publications`, `deletions` | State that both families share; deletion plans for an item with children |
| `editorial` | Creation and editing context: creatable types, field capabilities, main-collection choices |
| `accounts`, `ownership`, `profileAddresses` | Account profiles, ownership of managed accounts, fixed profile addresses |
| `occurrences`, `series`, `runOccurrences` | Occurrences and history of a collection, occurrences of one series, all occurrences of the actor's programme runs |
| `catalogue`, `discovery`, `programmes`, `crawler` | Search, discovery sections, programme outlines, reads for crawlers |
| `categories`, `people`, `locations`, `media` | Shared vocabularies and media |
| `personalMarks`, `programmeRuns`, `personalStream`, `foregroundNotifications`, `privateFeeds`, `exports` | Favorites and other marks, programme starts, the personal stream, notification polling, private feeds, complete exports |
| `authentication` | Browser and API sessions, client tokens, registration, password recovery, identity changes, social sign-in, CAPTCHA, own erasure |
| `operations` | Administration: accounts, roles, integration credentials, imports, installation, diagnostics, retention, moderation and maintenance |

Optional facets are `null` until you enable the capability (see [installation](installation.md#optional-capabilities)).
[CalendifyApi](../src/Api/CalendifyApi.php), [Authentication](../src/Api/Authentication.php) and
[Operations](../src/Api/Operations.php) list every facet with its interface.

Each capability has a directory under `src/Api/`. Its root contains the operation interfaces, `Dto` contains inputs and
results, `Value` contains immutable values and enums, and `Configuration` contains policies that the host configures.
`Api\Value\Identity` is shared by all capabilities. `Api\Host` contains operations for trusted host adapters (see
[extensions](extensions.md#host-integration)). All other namespaces are private.

## Actors and permissions

Most operations take an actor as the first argument: the `AuthenticatedAccount` of the current request, or `null` for
an anonymous visitor. Get the actor from the configured authentication operations, as in
[getting started](index.md#get-the-actor). Never build an actor from a UUID in a request.

Core checks the current roles, account state, resource rights and credential scope in every operation. Choosing a facet
or holding an identity grants nothing. A public calendar does not make its private entries readable.

## Identities and families

`Api\Value\Identity` is the public UUID of an object. Publications have one of two closed families, `PublicationKind`:
`Entry` (wire and storage value `content`) and `Collection` (`collection`). Type keys, provider keys and permission
actions are open strings, because plugins add their own.

```php
$resource = $api->forKind(PublicationKind::Collection);
$collection = $resource->get($actor, $id, 'en');
$choices = $api->editorial->mainCollectionChoices($actor, $id);
```

`get` returns `null` when the object does not exist or the actor cannot read it; the two cases look the same. When you
do not know the family, use `$api->find($actor, $id)` for a UUID or `$api->resolve($actor, $publisher, $slug)` for a
publisher's address.

## Create and update

Create a publication with `PublicationDraft::forType()` and a type provider or its descriptor, as in
[getting started](index.md#create-an-event). The type selects the payload schema and encodes the type-specific data.
Core checks the type, the payload and the permission when it creates the item. `PublisherEditingContext::$creatable`
(from `editorial`) lists the types that the actor may create. The generic `PublicationDraft` constructor stays
available for custom payloads.

Select the audience with `Api\Value\Visibility` and the release state with
`Api\Publishing\Value\Publication\PublishingState`: in `PublicationDraft`, `withVisibility()`, `withState()`,
`accounts->createManaged()` and `AccountPatch::withProfileVisibility()`. In 0.0.1 these inputs also accept the string
values, and results contain the string values, for example `Visibility::Public->value`. A later 0.0.x release can
change this.

Update with the typed patch of the family, `EntryPatch` or `CollectionPatch`:

- A new patch changes nothing. `with…()` sets a field, and `without…()` clears an optional field.
- Supply the version that you read. If the object changed since then, the update fails and changes nothing.
- Core checks the field rights, applies related changes together and returns a `PublicationRevision` with the next
  version and safe warnings.
- A manager who may change an item but not read it gets only the acknowledgement, without the item's content.

Membership changes and deletions have their own versions; use the values that their operations return.

## Temporal reads

```php
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;

$reader = $api->occurrences ?? throw new LogicException('Enable calendify_core.calendar_reader.');
$page = $reader->read($actor, $collection,
    new OccurrenceQuery('2026-11-01', '2026-12-01', 'Europe/Lisbon', 'en'));
```

- Dates are civil dates. The start date is included, the end date is not. The window must fit into the configured
  [read windows](installation.md#read-windows).
- Timed occurrences are evaluated in the requested time zone. All-day (DATE) occurrences stay civil dates; do not convert
  them to UTC instants. Unknown times, relative programme times and recurrence exceptions are separate values.
- To get the next page, pass `$page->nextCursor` with the same actor and query. `null` means that there are no more
  items. A cursor grants no access.
- Pagination is live: writes between two pages can change later pages. A read is not a snapshot.
- If Core cannot complete a read, for example because a provider capability is missing or prepared data is stale, it
  fails. It never returns an incomplete page as complete.

## Results

| Result | Content |
|---|---|
| `CollectionOccurrencePage`, `CollectionHistoryPage` | Occurrences of a collection; the collection is `$page->collection` (in JSON and XML the field is `calendar`) |
| `CatalogueOccurrencePage`, `PersonalStreamPage` | Occurrences without a single collection |
| `OccurrenceItem` | The target, its evaluated time and a `PublicationProjection` of the publication (with or without body, depending on the requested representation) |
| `PublicationRevision`, `AccountRevision`, `ImportSourceRevision` | Identity and version after a write; no access to private fields |
| `MembershipChangeResult` | The new collection version and, if changed, the entry version |

A "page" is a bounded result with a cursor, not a screen.

## Failures

Catch `Api\Exception\Failure` and handle its ten `FailureKind` categories. `publicCode()` is a safe, more specific code.
`detailCode()` is an optional reason for special handling; you do not need a handler for every detail code. Never show
`getMessage()`, previous exceptions or detail codes to users.

This example reads occurrences for dates that a user submitted. `$api`, `$readLimits` and the collection come from your
container and the authorized context:

```php
use Calendify\Core\Api\Exception\{AccessDenied, Failure, InvalidInput};
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;

try {
    $reader = $api->occurrences ?? throw new \LogicException('Enable the occurrence reader.');
    $page = $reader->read($actor, $collection,
        new OccurrenceQuery($dateFrom, $dateUntil, 'Europe/Lisbon', 'en'));
} catch (Failure $failure) {
    $message = match ($failure->kind()) {
        FailureKind::InvalidInput => 'Please check the supplied values.',
        FailureKind::Authentication => 'Please sign in again.',
        FailureKind::AccessDenied => 'You do not have permission for this operation.',
        FailureKind::NotFound => 'The requested item is unavailable.',
        FailureKind::Precondition, FailureKind::Conflict => 'Reload the item before trying again.',
        FailureKind::RateLimited => 'Please wait before trying again.',
        FailureKind::Unavailable, FailureKind::Incomplete => 'This operation is temporarily unavailable.',
        FailureKind::Internal => 'The request could not be completed.',
    };
    if ('request.invalid' === $failure->publicCode()
        && 'time.invalid_window' === $failure->detailCode()) {
        $message = 'Choose an end date after the start, within '.$readLimits->maxWindowDays.' days.';
    }
    $fields = $failure instanceof InvalidInput || $failure instanceof AccessDenied ? $failure->fields : [];
    $error = ['code' => $failure->publicCode(), 'message' => $message, 'fields' => $fields];
    // Render $error with your escaping, translation and form conventions.
}
```

For example, an eight-day window with a seven-day limit gives the kind `InvalidInput`, the public code
`request.invalid`, the detail code `time.invalid_window` and the fields `dateFrom` and `dateUntil`. Fields contain
names, never the rejected values. Use your own translation service; Core has no message catalogue for exceptions. The
[error reference](failure-codes.md) lists all kinds and public codes.

After a failed write with external effects, for example an e-mail, read the current state before you repeat it.

## Exports and personal reads

`exports` (`PublicationExportsInterface`) has `exportEntry`, `exportCollection`, `exportProgrammeRun` and
`exportFavoriteSessions`. Each export contains the complete authorized selection and uses the installed formatter for
the requested format key. The REST API offers iCalendar, RSS and Atom; other formats are available through the Library
API and your own routes.

`personalStream->read()` returns the actor's personal stream: followed content and programme runs together.
`personalStream->favoriteSessions()` returns the actor's favorite sessions; REST offers it as `/account/schedules`.
`runOccurrences->read($actor, $window)` returns all occurrences of the actor's active programme runs in a window, without
other content. It works also when the personal stream reader is disabled, and it has no REST operation.

## Imports

`$api->operations->imports` groups eight interfaces, because each step has its own authority and transaction rules:

| Facet | Operations |
|---|---|
| `sources` | `register`, `current`: an import source of a publisher and its version |
| `items` | `apply`: one typed publication with a stable external identity |
| `graphs` | `apply`, `applyAtomic`: typed graphs, also as one atomic batch |
| `documents` | `apply`: a bounded document, parsed by an installed importer |
| `inputs` | `prepare`: admission and import plan for a bounded document |
| `runs` | `begin`, `current`, `advance`: a durable run that imports graph after graph |
| `completions` | `preview`, `complete`: reconcile a complete source and accept deletions |
| `aliases` | `bind`: bind an external key to an existing target |

Core does not supply a document parser. `documents` and `runs` need an installed `Extension\Contract\Import\ContentImporter`;
`items` and `graphs` need none. The interfaces in [src/Api/Operations/Importing](../src/Api/Operations/Importing)
define the inputs and results.

## Other notes

- `media->publication()` returns the media of a publication, or `null` when the publication is missing or not readable.
  `operations->mediaMaintenance` finishes deletions that were already authorized.
- `operations->providerRoleRequests` handles requests for the `calendify.provider` role. It has no relation to OAuth
  providers.
- `authentication->providerProofs->loginMethods()` returns the password and linked providers of the actor, for example
  before a re-authentication.
- Reads do not lock. They see committed data, and they reserve nothing: every later write checks permissions and
  versions again.
