# Architecture

This document is for contributors. It describes the source layout, the dependency rules and the invariants that a
change must keep. Users of the bundle need only the public contracts described in the other guides.

## Source layout

Core is one Symfony bundle. Public contracts are grouped by capability; private feature modules keep their rules,
workflows, SQL and adapters together.

```text
config/          definition.php (configuration schema) and services.php (service loader)
  services/
    core/        Always loaded: public and configured services, one file per area
    features/    Loaded when services.php enables the capability
    http/        Loaded when the Core REST API is enabled, one file per area
    internal/    Always loaded: private building blocks without configuration, one file per area
resources/       Shipped schemas, OpenAPI texts and other package assets
migrations/      Migration identities of the schema
src/
  Api/           Application capabilities, DTOs, values, configuration and failures
  Extension/
    Contract/    Plugin interfaces and exchanged types, by capability
    Builtin/     Supplied plugins using those same interfaces and registries
  Integration/
    Contract/    Host-implemented ports and their exchanged DTOs
    Http/        Stateless request/response helpers for host adapters
    Host/        Supplied host adapters
  Module/
    Access/      Current principals, configured roles and scoped grants
    Accounts/    Identity, sessions, account profiles and ownership
    Publishing/  Entries, collections, composition, vocabularies and authored time
    Time/        Pure provider preparation and temporal evaluation
    Calendar/    Authorized occurrence reads, preparation, derived metadata and exports
    Catalogue/   Search, discovery, undated outlines and occurrence projection
    Personal/    Marks, programme runs, streams and feeds
    Media/       Custody, rights, uses, derivatives and delivery
    Importing/   Sources, stable identities, graph application and durable progress
    Privacy/     Erasure plans, verification and cleanup
    Operations/  Installation, maintenance, diagnostics and retention
  Orchestration/ Cross-area transactions and workflows
  Shared/        Cross-area rules, foundations and REST/installation composition
tests/           Unit, Integration and Architecture tests, and synthetic Fixtures
```

## Dependency rules

- **Api** contains the interfaces that Core implements, with their `Dto`, `Value` and `Configuration` types. Public
  method signatures and properties may refer only to public Core types (`Api`, `Extension/Contract`,
  `Integration/Contract`) or to PHP and dependency types.
  [PublicSignatureTest](../tests/Architecture/PublicSignatureTest.php) checks this rule.
- **Module** directories are private feature modules of the one bundle, not separate packages. A module's `Persistence`
  directory owns its SQL, parameter binding and storage-identity conversion. Query classes follow a use case or a read
  result, not one repository per table. HTTP and console adapters call public Library operations; they never access
  tables.
- **Orchestration** makes cross-area atomic work visible: `Publications`, `CreatePublication`, `ImportGraphWorkflow`,
  `AccountErasure` and `TransactionManager`.
- **Shared** contains cross-area rules, pure foundations and composition. It is not a strict lower layer: five files
  refer to modules on purpose. The [guard fixture](../tests/Fixtures/Shared/shared-module-references.json) lists these
  references and their reasons; a new reference needs an ownership review.
- Core never depends on optional plugins or on a host application. Pure time evaluation does not decide authorization.

The tests in `tests/Architecture` check these rules.

## Service wiring

`CalendifyCoreBundle` defines the configuration schema and calls `config/services.php` once. That file loads the service
files in a fixed order and holds every load condition. Each service has exactly one definition, in the file of its area
(see the layout above).

- Services receive their dependencies and their policy objects (`ReadPolicy`, `ExportPolicy`, …) through the
  constructor. Policies are not carried on the database connection.
- Private service IDs start with `calendify.core.`. Public interfaces and host ports have aliases; concrete classes
  have none. Authored HTTP services that exist once per family have explicit IDs such as `calendify.api.entries.context`
  and `calendify.api.collections.context` in [http/publishing.php](../config/services/http/publishing.php).
- There is no runtime service locator. API Platform locator keys identify providers and processors; they are not
  public aliases.
- `new` is fine for operation-local state and for helpers that are bound to one purpose, for example `SessionRows`
  built by `SessionWorkflow`. Do not turn stateful helpers into shared services only to avoid `new`.

## Request path

A REST request follows this path:

```text
method and path → Resource → State provider or processor → Library interface → module implementation → Persistence
```

Example read: `GET /entries/{id}` is declared in
[EntryResource](../src/Module/Publishing/Http/Resource/EntryResource.php).
[PublicationProvider](../src/Module/Publishing/Http/State/PublicationProvider.php) gets the actor from the firewall
(or an anonymous context) and calls `EntryApiInterface::get`. [Entries](../src/Module/Publishing/Entries.php) delegates
to [Publications](../src/Orchestration/Publications.php). `PublicationAccess` admits the current metadata before texts
and payload are loaded; `PublicationQueries` and `TextQueries` read with DBAL, and `PublicationViewMapper` builds the
projection.

Example write: `PATCH /entries/{id}` selects
[AuthoredPatchProcessor](../src/Module/Publishing/Http/State/AuthoredPatchProcessor.php). It parses `If-Match`, converts
the input into an `EntryPatch` and calls `EntryApiInterface::update`. [PublicationEdits](../src/Module/Publishing/PublicationEdits.php)
checks the action and field rights under the write lock, advances the version, updates related state, records the audit
and flushes the derived read metadata before commit. The processor returns the readable representation, or only the
identity and version for a manager without read access.

Names show responsibilities:

| Name | Responsibility |
|---|---|
| `…Resource` | Transport metadata and OpenAPI declarations of one resource |
| `…Provider`, `…Processor`, `…State` | API Platform read, write, or both, at the transport boundary |
| `…Interface` in `Api` | A domain operation |
| `…Workflow` | Coordinates policy and effects of an operation |
| `…Queries` | SQL and binding; never decides authorization |
| `…Mapper` | Builds a projection after admission |
| `…Page` | A bounded result with continuation, not a screen |

The OpenAPI documentation of an operation is declared on its resource. Shared building blocks are defined once in
[OperationCatalog](../src/Shared/Http/Documentation/OperationCatalog.php) and applied by `OpenApiFactory`, which keeps
host components and paths unchanged.

## Transactions and operation state

- `TransactionManager::read` refuses to run inside an active SQL transaction. It opens a read scope, uses non-locking
  autocommit queries and closes the scope in `finally`. A read can see changes that commit during the read; it is not a
  snapshot and reserves nothing.
- A write starts fresh operation facts and a deferred success log for each attempt. Before commit, the transaction
  manager flushes changed calendar candidates and then classification changes, in this order. An atomic import collects
  the affected periods and refreshes them before its commit.
- A rollback discards pending facts and log events. Success events are emitted after commit. Delivery, file effects and
  durable cleanup follow their own protocol; a later failure of an external sink does not undo a committed write.
  Denials keep their audit.
- Row and mapping caches belong to one operation. Shared services keep only immutable configuration and injected
  collaborators, never the result of a previous actor or operation.
- Status reads (login methods, import sources and runs, moderation status) do not lock. Writes lock and check versions
  and checkpoints again. The OAuth callback changes state and uses write transactions. Conditional repair of prepared
  data runs in separate transactions after the source read.

## Temporal and persistence invariants

- Authored time definitions, placement identities, occurrence targets and personal programme-run anchors are distinct
  values.
- Persisted provider and preparation identities and the migration payloads do not depend on PHP class names. Moving a
  class must not change them.
- SQL projections, batching, lock order, current authorization and complete temporal output are part of the contract.
- Derived metadata speeds up reads but never grants access. If it is missing or invalid, Core uses the canonical path
  or refuses; it never returns a partial result as complete.
- `Module/Calendar/Preparation` maintains derived candidate and classification data; `Module/Calendar/Freshness`
  selects and verifies the read policy; `Module/Time` prepares provider definitions without any viewer authorization.
- `ReadPolicy` combines independent choices: freshness (`controlled_writes` or `verify_on_read`), selected checks,
  classification cache mode and pagination (`live_keyset` or `strict_restart`).

## Responsibility map

| Public capability | Private owner |
|---|---|
| `IdentityAccess` | Accounts, with Access for current authority; own erasure uses Privacy |
| `Publishing` authored operations | Publishing, with Orchestration for atomic publication and membership work |
| `Publishing` catalogue, discovery, programme outline | Catalogue, with current Publishing admission |
| `Publishing` categories, locations, people | Publishing vocabulary |
| `Temporal` reads and exports | Calendar, Time, Publishing (authored definitions) and Personal (runs, sources) |
| `PersonalUse` | Personal, using Calendar and Time evaluation |
| `Media` | Media; Privacy for erasure |
| `Operations/Importing` | Importing and its Orchestration workflows |
| Other `Operations` | Operations; Accounts for role, account and client administration; Publishing for moderation; Media for pending deletions; Privacy for operator erasure |
| `Api/Host` | The owning feature module and the REST composition |

Inside Accounts, the directories `Authentication`, `Registration`, `Social`, `Identity`, `Profile`, `Clients`,
`Ownership`, `Administration`, `Payload` and `Configuration` group the collaborators; `ProviderRoleRequests` in
`Administration` is the provider-role approval, not OAuth.

## Shared groups

| Group | Purpose |
|---|---|
| `Access` | Installed capability availability for feature admission |
| `Text` | One rule for publication texts, used by several modules |
| `Extension` | `TypeRegistry`: installed type descriptors and schemas |
| `Time`, `Paging` | Civil and UTC resolution, time-data observation, ordering, ranks and cursor encoding |
| `Json` | Strict parsing and payload-schema validation |
| `Operation` | Operation scope, facts and caches with a defined lifetime |
| `Persistence` | DBAL session setup, request audit, identity conversion, cross-area deletion references |
| `Security` | Authorization denial, cursor signing, limiter policy and storage, protected directories |
| `Log`, `Console` | Safe operation records and console error translation |
| `DependencyInjection` | API facade assembly, connection creation and the REST configuration schema |
| `Installation` | Installation admission, schema history and migration execution |
| `Http` | Core REST composition: owned-resource gates, metadata, errors, ETags, OpenAPI and XML |

Plugin registries are private: types in `Shared/Extension/TypeRegistry`, time providers in `Module/Time/RuleRegistry`,
export formats in `Module/Calendar/Export/FormatterRegistry` and importers in `Module/Importing/ImporterRegistry`.

## HTTP and host locations

| Location | Role |
|---|---|
| `Module/<Area>/Http` | Private REST resources, state providers and processors, serializers and preconditions of a feature |
| `Shared/Http` | Private REST composition across features; it does not take over unrelated host routes or resources |
| `Integration/Http` | Public stateless helpers for host adapters; they grant nothing |
| `Api/Host` | Public operations that trusted host adapters call |
| `Integration/Host` | Supplied adapters that a host registers, for example the redacting logger |

Feature lifecycle hooks stay in their feature: serving admission is `Module/Operations/Http/BeforeServing`, the role
cache warm-up is in `Accounts/Configuration`, and console error translation is in `Shared/Console`.
