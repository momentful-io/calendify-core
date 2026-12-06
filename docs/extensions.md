# Extensions and host integration

Calendify Core has three kinds of extension points:

| Namespace | Who implements it | Examples |
|---|---|---|
| `Extension\Contract` | Plugins | Content and collection types, time providers, export formats, importers, discovery sources |
| `Integration\Contract` | The host application | Confirmation delivery, CAPTCHA, media storage, session writes, erasure participants |
| `Api\Host` | Core, called by host adapters | API authentication, request limits, serving admission, guarded session writes, audit correlation |

Supplied built-in plugins are in `Extension\Builtin` and use the same contracts. `Integration\Http` and `Integration\Host`
contain helpers and adapters for hosts. All other namespaces (`Module`, `Orchestration`, `Shared`) are private; plugins
must not use them or read Core tables.

Installed plugins are trusted PHP code. Core still checks authorization, validates their results and owns all writes.

## Examples

Use the Core source checkout for these examples. Composer distribution archives omit `examples/`.
From the `calendify-core` directory, run `composer install` once, then choose what you want to build.

| What you want to build | What your PHP class does | Run locally |
|---|---|---|
| [An entry type](../examples/content-type/README.md#build-your-own-entry-type) | `ContentTypeProvider` defines a lesson's fields and checks when it needs a summary. | `php examples/content-type/try.php` |
| [A collection type](../examples/content-type/README.md#build-your-own-collection-type) | `CollectionTypeProvider` defines a programme and checks which lessons can be attached at a given position. | `php examples/content-type/try-collection.php` |
| [An export format](../examples/csv-export/README.md#build-your-own-export-format) | `PublicationFormatter` turns the occurrences the caller may read into CSV rows. | `php examples/csv-export/try.php` |

Each guide includes a change you can make and the output to expect. The scripts use sample data in memory.
The same guides show how to register the classes in a Symfony host, grant the type actions or request an export.
For a reusable extension, put your classes in a Composer package with PSR-4 autoloading and require `calendify/core`.

## Publication types

Publication types are the main extension point for content and collections. 

There are two families of publication types: entries and collections. Entries are authored content, and collections are containers of entries. Examples for entries are events, sessions and lessons. Examples for collections are calendars, schedules and learning programmes.

Implement `Extension\Contract\Type\ContentTypeProvider` for entries or `CollectionTypeProvider` for collections. Both extend
`PublicationTypeProvider`. Add `QueryableTypeProvider` to declare query attributes. Register the provider with the tag
`calendify.type`:

```php
$services->set(MyTypeProvider::class)->autowire()->tag('calendify.type');
```

A provider describes its type with a `TypeDefinition`, supplies its payload JSON Schema and validates payloads. Validation
returns typed `Violation`s; it cannot widen the caller's permissions. Core validates the common fields, checks the
actions that the descriptor names and stores the publication.

To add a content type:

1. Start with [LessonType](../examples/content-type/src/LessonType.php) and its
   [schema](../examples/content-type/schema/lesson.json). Fill the six required descriptor fields and add only the
   validation that is specific to your type.
2. A matching collection type, for example
   [LearningProgrammeType](../examples/content-type/src/LearningProgrammeType.php), declares its dependency on the entry
   type and optional capabilities such as `personallyStartable`.
3. Register the providers ([services.php](../examples/content-type/services.php)). A plugin package normally uses
   Composer PSR-4 autoloading.
4. Add roles with the type's actions. **`access.roles` replaces the complete built-in role map**, so start from the
   complete [roles.php](../examples/content-type/roles.php) (see [roles](installation.md#roles)). Run
   `calendify:setup install`, then grant the role. `calendify:roles actions` shows the actions of your type.
5. Create and read content through the public API, as in [invoke.php](../examples/content-type/invoke.php).

### Type descriptor

To register a type, the provider returns a `TypeDefinition` with its descriptor containing information about the type, its payload schema and its capabilities. [TypeDefinition](../src/Extension/Contract/Type/TypeDefinition.php) has the following fields - start with the six required fields and enable optional capabilities only when the type needs them.

| Field | Default and meaning | Family |
|---|---|---|
| `key` | Required. Stable namespaced type key, for example `example.lesson` | both |
| `kind` | Required. `PublicationKind::Entry` or `PublicationKind::Collection` (`Api\Publishing\Value\Publication`) | both |
| `payloadSchema` | Required. `urn:` identifier of the payload JSON Schema that the provider supplies | both |
| `createAction`, `manageAction`, `publishAction` | Required. Actions for creation, management and publication. `manageAction` does not imply read access. | both |
| `allowsRepeatedChild` | `false`. The same child can be placed more than once (not recurrence). | both |
| `dependencies` | `[]`. Type keys that must be installed; the registry rejects missing types and cycles. | both |
| `contractVersion` | `'0.1'`. The only accepted descriptor version | both |
| `linkAction`, `locationAction`, `categoryAction` | `null`. Actions for editing website links, locations and categories | both |
| `personAction`, `personRoles` | `null`, `[]`. People assignment; set both or neither | content |
| `contextType` | `null`. Required parent type of the opposite family | both |
| `supportsRecurrence` | `false`. The type accepts recurring time definitions (a time provider still evaluates them) | both |
| `personallyStartable` | `false`. People can start the collection on a date of their choice | collection |
| `roomAction` | `null`. Action for editing rooms | collection |
| `resolveRelativeFromContext` | `false`. Resolve relative times from the `contextType` parent; requires `contextType` | collection |
| `derivePeriodFromMembers` | `false`. The collection's period follows its entries | collection |

Keys and actions use lower-case namespaced syntax and have at most 96 bytes. Invalid descriptors fail with detail codes
such as `type.invalid_descriptor`, `type.incompatible_descriptor`, `type.duplicate`,
`type.dependency_cycle` or `type.invalid_<capability>_capability`.

### Supplied types

Calendify Core supplies six publication types in `Extension\Builtin\Type`. They form three pairs of a collection and
its entries. Each class has its key as a constant, for example `CalendarType::KEY`.

| Class | Key | Family | Purpose |
|---|---|---|---|
| `CalendarType` | `calendify.calendar` | collection | A calendar that people follow. It contains entries with absolute dates, for example events. |
| `EventType` | `calendify.event` | entry | An event on a date or at a time, also recurring, with locations, people, categories and website links. |
| `ScheduleType` | `calendify.schedule` | collection | The detailed schedule of one event, for example the talks of a conference. It has rooms, and its period follows its sessions. |
| `SessionType` | `calendify.session` | entry | A talk, workshop or other part of a schedule, with clock times, people and locations. |
| `ProgrammeType` | `calendify.programme` | collection | A reusable sequence with relative dates, for example a course. Each person starts it on a date of their choice. |
| `EntryType` | `calendify.entry` | entry | Reusable content with a relative time, for example one day of a course. Several programmes can contain it. |

The supplied time providers are `FixedRuleProvider` (`calendify.fixed`), `RelativeRuleProvider` (`calendify.relative`)
and `RecurrenceRuleProvider` (`calendify.recurrence`) in `Extension\Builtin\Time`.

Some functions are at the moment available only for the supplied types and providers: event relations (follow-up and
substitute events), session filters by track and format, liked sessions in the personal agenda, rolling schedule
exports, the default calendar export limit, the optimized SQL evaluation of the three time providers and the occurrence
history, which uses the fixed provider. Your own types and providers use the general registry and the capabilities that
their descriptors declare.

## Time providers

Time providers supply the time handling for a publication type. 

Implement `Extension\Contract\Time\TimeRuleProvider` and register it with the tag `calendify.time_rule`. 
Optional contracts enable more capabilities:

| Contract | Enables | Without it |
|---|---|---|
| `TimeRuleProvider` | Descriptor, schema, input validation, evaluation in a window, lookup of an original slot | Required |
| `PreparedTimeRuleProvider`, `PreparedTimeRule` | Prepare a definition once and reuse it within a read | Core calls the provider for each evaluation |
| `SearchableTimeRule` | Complete search for existing slots before a bound | Operations that need search report the capability as unavailable |
| `ChronologicalTimeRule` | Search can stop at the first valid slot | Search evaluates all necessary candidates |
| `RelativeUnitReadProvider` | Shared pruning and reuse for relative units (see its [contract](../src/Extension/Contract/Time/RelativeUnitReadProvider.php)) | Core evaluates every relative row canonically |

A provider keeps civil, UTC and relative times distinct and returns complete results or fails. Its key, schema and
preparation version are persisted identities: never change them for an existing provider, also not when you move
classes. History extraction is available only for the supplied fixed provider. See the
[supplied providers](../src/Extension/Builtin/Time).

## Export formats

Export formats describe how to render a publication as a document in a specific format.

Implement `Extension\Contract\Export\PublicationFormatter`. It declares its format keys and media types in `formats()`.
Core collects and authorizes the complete export as an `AuthorizedExportSnapshot` before it calls the formatter. The
formatter returns a complete `FormattedPublication`; it does not load data and does not return partial output.

All formatters, including the supplied `Extension\Builtin\Export\CalendarFormatter` (iCalendar, RSS, Atom), use the
same registry. Duplicate format keys fail. With autoconfiguration, the tag `calendify.export_formatter` is added
automatically:

```php
use Calendify\Core\Extension\Builtin\Export\CalendarFormatter;

$services->set(CalendarFormatter::class)
    ->args(['$links' => service('app.canonical_publication_link')])
    ->autoconfigure(); // supplied ics, rss and atom
$services->set(App\Export\PartnerFormatter::class)
    ->autowire()->autoconfigure(); // your own formatter with other keys
```

**Canonical links.** The supplied formatter needs a closure `(Identity $id, string $kind): string` that maps an identity
to a URL of your application. `$kind` is one of:

- `content` or `collection`: an authored publication;
- `programme_run`: a personal programme start, private to its owner;
- `agenda`: the account itself, or an account-and-context identity.

Map `programme_run` and `agenda` to private, authenticated views, and never publish them as public pages. A URL does not
grant access. RSS and Atom use the link for the feed header; Atom also uses `urn:uuid:<id>` as feed id. The
[CSV example](../examples/csv-export/README.md) contains a link factory and a host route that serves only public data.

Formats other than iCalendar, RSS and Atom are available through the Library API and your own routes; the Core REST
API does not offer them. Their item limit is `exports.additional_format_items` (see
[export limits](installation.md#export-limits)). A formatter can use `ExportEvent::original` to show the original time
of a changed occurrence.

## Importers and discovery sources

| Extension | Contract and tag | Responsibility |
|---|---|---|
| Document importer | `Extension\Contract\Import\ContentImporter`, `calendify.importer` | Parse a bounded document into typed import graphs. Core owns the source authority, identities, writes, reconciliation and progress. |
| Discovery source | `Extension\Contract\Discovery\DiscoveryProvider`, `calendify.discovery_provider` | Supply discovery candidates for an authorized context. Core checks again that each candidate is readable. |

`ContentImporter` and `PublicationFormatter` get their tags through autoconfiguration. Register the other tags
explicitly. Core supplies no document importer; typed graph imports need none. External source keys identify import
state; they are not a compatibility layer.

## Host integration

**Confirmation delivery.** Registration, password recovery and identity changes need a service for
`Integration\Contract\IdentityAccess\ConfirmationDelivery`. Core calls it after the commit. Do not log the tokens, and do
not treat a committed request as a delivered message.

**Browser sessions.** A browser adapter uses `Api\Host\GuardedSessionWritesInterface` with your
`Integration\Contract\IdentityAccess\NativeSessionWriter`. The writer must index pending session state, so that account
erasure can remove interrupted writes. Never take a callback or an account selector from HTTP input.

**Host operations.** The interfaces in `Api\Host` give trusted host adapters API authentication, request limits,
serving admission, guarded session writes and audit correlation. Inject them directly; `CalendifyApi` does not contain
them.

**Media storage.** The bundle supplies protected local storage. Your own storage implements `OriginalStorage` and, with
erasure, `OriginalPrivacyStorage`. Writes of an immutable key are idempotent; different content for the same key is a
conflict.

**Erasure participants.** Every host store with account data implements
`Integration\Contract\IdentityAccess\AccountStateCleanup` with the tag `calendify.account_state_cleanup`. It has a stable
key, reports readiness before confirmation and cleans up idempotently after the erasure. A confirmed erasure does not
complete while a participant is missing.

**HTTP helpers and logging.** [Integration/Http](../src/Integration/Http) contains stateless helpers that parse Core's
public query grammar in your own controllers. `Integration\Host\OperationalLogger` can decorate your logger: it keeps
safe Core request and failure data and redacts other messages and context. Presentation defaults and forms belong to
your application; shared rules and authorization stay in Core.

## Social providers

`accounts.social.providers` configures the supplied social sign-in. Each instance has an open key (for example
`company_login`), a `type` (`google`, `facebook` or `github`), `client_id`, `client_secret` and `redirect_uri`. Install
`knpuniversity/oauth2-client-bundle`, `league/oauth2-client` and the package for each type you use
(`league/oauth2-google`, `league/oauth2-github`, `league/oauth2-facebook`).

| Type | `graph_version` | `request_email` |
|---|---|---|
| `google`, `github` | Omit or `null` | `false` by default; `true` requests e-mail evidence from the provider |
| `facebook` | Required, for example `v24.0`; use a version that your provider application supports | Must be `false` |

Invalid settings fail with `social.invalid_configuration` (`social.email_evidence_unavailable` for e-mail with
Facebook). `signup_email_policy` (`defer` or `require_verified`) can override the general sign-up policy. An instance
with `api_redirect_uri` is also available for API sign-in. Core has no discovery of other provider services: a tagged
service does not add a provider, and the social interfaces in `Integration\Contract\IdentityAccess` describe the
supplied adapter.

## Contract reference

| Contracts | Registration | Supplied implementation |
|---|---|---|
| [Type](../src/Extension/Contract/Type): `PublicationTypeProvider`, `ContentTypeProvider`, `CollectionTypeProvider`, `QueryableTypeProvider` | Tag `calendify.type` | Six built-in types |
| [Time](../src/Extension/Contract/Time): `TimeRuleProvider`, `PreparedTimeRuleProvider`, `PreparedTimeRule`, `SearchableTimeRule`, `ChronologicalTimeRule`, `RelativeUnitReadProvider` | Tag `calendify.time_rule` on the provider; the other objects are returned by it | Fixed, relative and recurrence providers |
| [Export](../src/Extension/Contract/Export): `PublicationFormatter` | Tag `calendify.export_formatter` (autoconfigured) | `CalendarFormatter` (iCalendar, RSS, Atom), registered by the host |
| [Import](../src/Extension/Contract/Import): `ContentImporter` | Tag `calendify.importer` (autoconfigured) | None |
| [Discovery](../src/Extension/Contract/Discovery): `DiscoveryProvider`, `DiscoveryPage` | Tag `calendify.discovery_provider`; `DiscoveryPage` is a result that Core issues | Built-in discovery sources |
| [IdentityAccess](../src/Integration/Contract/IdentityAccess): `ConfirmationDelivery` | Service alias | None; required for confirmation workflows |
| `CaptchaPresentation`, `CaptchaStore` | Service alias | PNG image and file store |
| `NativeSessionWriter` | Passed to `GuardedSessionWritesInterface` | None |
| `AccountStateCleanup` | Tag `calendify.account_state_cleanup` | Media-original cleanup; the host adds one for each of its own stores |
| `SocialProvider`, `SocialBrowserProvider`, `SocialAccountBrowserProvider`, `SocialSignupBrowserProvider` | `accounts.social.providers` | Configured OAuth adapter |
| [Media](../src/Integration/Contract/Media): `OriginalStorage`, `OriginalPrivacyStorage` | Service alias | Protected local storage |

The values that these contracts exchange (for example `TypeDefinition`, `Violation`, `RuleInput`, `OccurrenceSlot`,
`AuthorizedExportSnapshot`, `ImportGraph`) are in the same directories.

## Payload schema versions

Each payload schema of Core has the revision `1`, for example `urn:calendify:payload:content-event:1`. Type descriptors
select the installed schema, and `schemas()` supplies its definition. The media provenance schema has the optional
marker `reviewedAttribution`: omit it for unreviewed private provenance; only `true` allows public attribution, and
`false` is invalid. The storage contract is `calendify-storage/1`. Schema revisions, the package version, PHP contract
versions and external standards such as JSON Schema or OpenAPI are independent of each other.
