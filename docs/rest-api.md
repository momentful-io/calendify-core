# REST API

The optional REST API offers the Library operations over HTTP. It is built on API Platform and follows the same rules:
Core checks the current permission for every request, and the API never exposes private data of other accounts.
[Installation](installation.md#rest-api) explains how to enable it. The examples use the default prefix `/api/v1`.

Use HTTPS outside a local test setup. Never put access or refresh tokens into a URL or into persistent browser storage.

## OpenAPI document

`GET /api/v1/docs` with `Accept: application/vnd.openapi+json` returns an OpenAPI 3.1 document that contains only the
Core operations. Your application's own API Platform document stays separate. Core schema and security names start
with `Calendify`; if your application already uses such a name, Core adds a suffix. The calendar response has its own
[JSON Schema](../resources/openapi/calendar-page-1.schema.json).

## Quick start

Public reads need no account. The UUIDs below are examples; use those of your installation:

```sh
curl --fail-with-body -H 'Accept: application/json' https://calendar.example/api/v1/collections
curl --fail-with-body -H 'Accept: application/json' \
  'https://calendar.example/api/v1/collections/<calendar-uuid>/occurrences?dateFrom=2027-03-01&dateUntil=2027-04-01&timezone=Europe/Berlin'
```

**Sign in.** With `api.human_sessions: true` and native accounts, send `{"identifier":"ExampleAuthor","password":"…"}`
to `POST /api/v1/sessions`. The response contains an access token and a refresh token. Send
`Authorization: Bearer <access_token>` with authenticated requests. `POST /api/v1/sessions/refresh` takes the
`refresh_token`; `DELETE /api/v1/sessions/current` ends the session. After sign-out, discard the tokens. Integration
clients use the separate `/client-tokens` protocol; client tokens do not act as people.

**Create.** `POST /api/v1/collections` creates a calendar:

```json
{
  "publisher": "<publisher-uuid>",
  "type": "calendify.calendar",
  "locale": "en",
  "title": "Community calendar",
  "slug": "community-calendar",
  "payload": {"schema": "urn:calendify:payload:collection-calendar:1", "data": {}},
  "visibility": "public",
  "state": "published"
}
```

An event uses `POST /api/v1/entries` with type `calendify.event`, the event payload schema and a time such as
`{"shape":"date","startDate":"2027-03-14"}`. The OpenAPI document contains complete examples of all time shapes.

**Update.** A `GET` returns an `ETag`. Send it in `If-Match` with a `PATCH`, for example `{"title":"New title"}`. A
missing `If-Match` gives 428, an outdated one 412.

## Authoring without a PHP frontend

These reads give a frontend what it needs to offer only permitted actions. They do not grant anything: every write
checks permissions and versions again.

| Request | Result |
|---|---|
| `GET /account` | The signed-in person: identity, display preferences and `canCreatePublisher`. No e-mail, password or token data. |
| `GET /editorial/publishers` | The publishers that the person can author for |
| `POST /accounts` with `{"displayName":"…","visibility":"private"}` | A new managed publisher, if the policy allows it |
| `GET /editorial/publishers/{id}?type=calendify.event` | Creation check for a type: payload schemas, recurrence choices, field capabilities. Contextual types also need `context={parentUuid}`. |
| `GET /editorial/publishers/{id}/publications?locale=en&limit=30` | The authoring list, continued with `after` |
| `GET /editorial/publications/{id}?locale=en` | Editing capabilities, a separately admitted `preview` and the ETag for the next `PATCH`. A manager without read access gets `null` content fields. `field=categories` checks the category field. |
| `GET /accounts/{id}/revision` | Version and ETag of an account that the person manages |
| `GET /categories/{id}/editing`, `/locations/{id}/editing`, `/people/{id}/editing` | Editing check and ETag for vocabulary items |
| `GET /entries/{id}/series/{series}/occurrences?dateFrom=…&dateUntil=…&timezone=UTC` | The occurrences of one series of an entry, within the configured read window |

These responses are private and not cached. They refuse unknown or duplicate query parameters, condition headers and
request bodies.

## Resources by task

| Task | Library facet | REST resources |
|---|---|---|
| Entries and collections | `entries`, `collections` | `/entries`, `/collections` and their `/{id}` paths |
| Main collection of a publication | `editorial.mainCollectionChoices` | `/publications/{id}/main-collection/choices` |
| Place entries in collections | `collections.attach`, `revise`, `reposition`, `remove` | `/collections/{collection}/memberships` |
| Account profiles and settings | `accounts` | `/accounts/{id}`, `/account/settings` |
| Occurrences and history | `occurrences` | `/collections/{id}/occurrences`, `/collections/{id}/history` |
| Programmes and own starts | `programmes`, `programmeRuns` | `/programmes/{id}/outline`, `/account/programme-runs` |
| Personal reads | `personalStream`, `personalMarks` | `/account/stream`, `/account/schedules` (favorite sessions) and the mark resources |
| Vocabularies and media | `categories`, `people`, `locations`, `media` | Category, location and person resources, `/media/assets` |
| Imports | `operations.imports` | `/import-sources`, their runs, and the advance, reconciliation and completion operations |
| Authentication | `authentication` | Sessions, client tokens, registration, password and social-provider resources |
| Provider-role requests | `operations.providerRoleRequests` | `/account/provider-role-requests`, `/provider-role-requests/pending` and the decision paths |

Exports use the suffixes `.ics`, `.rss` and `.atom`, for example `/account/programme-runs/{id}/export.ics`.
Administration and maintenance operations, `runOccurrences` and additional export formats have no REST operation; use
the Library API or the console commands.

## Conditional requests and partial updates

- Copy the strong `ETag` of the current resource into `If-Match` for a write. Core compares it with the version of the
  object, independent of JSON or XML. A successful write returns the next `ETag` and the location.
- Account writes use account ETags; publisher ETags do not apply to them.
- A `PATCH` changes only the fields that it contains. `null` clears an optional field. A structured value replaces the
  whole field; Core does not merge it.
- Entry and collection `PATCH` have different field sets, and the installed type can restrict them further. Unknown
  members, wrong types and incompatible combinations fail without any change.
- JSON and XML both keep the difference between a missing field and `null`.

## Errors

Errors use `application/problem+json`:

```json
{
  "type": "about:blank",
  "title": "Unprocessable Content",
  "status": 422,
  "code": "request.invalid",
  "correlationId": "00000000000000000000000000000001",
  "detail": "The supplied values are invalid. Check the indicated fields and try again.",
  "fields": ["dateFrom", "dateUntil"]
}
```

| `FailureKind` | HTTP status |
|---|---:|
| `InvalidInput` | 422 |
| `Authentication` | 401 |
| `AccessDenied` | 403 |
| `NotFound` | 404 |
| `Precondition` | 412 |
| `RateLimited` | 429 |
| `Conflict` | 409 |
| `Unavailable`, `Incomplete` | 503 |
| `Internal` | 500 |

Transport errors use 400, 405, 406, 413, 415, 428 or 431. `code` is the public code from the
[error reference](failure-codes.md); do not derive the status from its prefix. `detail` is a readable English sentence,
not a translation key. `fields` names affected fields, never their values. Export refusals also name their limits.
Responses never contain exception messages, query values or database details. The Library's detail codes are not sent.

A client translates the few codes that it needs and uses the status for all others:

```js
const query = new URLSearchParams({dateFrom: '2026-01-01', dateUntil: '2026-01-09', timezone: 'UTC'});
const response = await fetch(`/api/v1/collections/${encodeURIComponent(calendarId)}/occurrences?${query}`, {
  headers: {Accept: 'application/json'}
});
if (!response.ok) {
  const problem = await response.json();
  const message = problem.code === 'request.invalid'
    ? 'Please check the dates and other supplied values.'
    : response.status === 401 ? 'Please sign in again.'
    : response.status === 403 ? 'You do not have permission for this operation.'
    : response.status === 404 ? 'The requested item is unavailable.'
    : response.status === 429 ? 'Please wait before trying again.'
    : 'The request could not be completed. Please try again later.';
  const fields = Array.isArray(problem.fields) ? problem.fields.filter(value => typeof value === 'string') : [];
  // Show message as text; use fields to mark the form controls.
}
```

A private object and a missing object both give 404; do not infer existence from a UUID. A network error has no problem
document; handle it separately and do not repeat writes blindly.

## Representations

- Request members and identity fields use camelCase.
- The `time` member of an occurrence has `shape`, `start_date`, `end_date`, `start_utc` and `end_utc`. The UTC values
  have the format `YYYY-MM-DD HH:MM:SS.ffffff` and are always UTC. DATE values are civil dates; do not convert them to
  instants in the viewer's time zone.
- Calendar responses keep the field name `calendar` for the collection.
- Authenticated and sensitive responses are private and not stored. Public responses have validators; a conditional
  read still checks the current permission.

## Unknown outcomes and retries

- `POST /entries` and `POST /collections` accept a `creationId`: the UUID of the new item, chosen by the client. If the
  response is lost, repeat the request with the same `creationId`. A repeated creation returns 409 and creates
  nothing; then read the item with that UUID.
- `POST /accounts` has no such identity. After a lost response, check the publisher list before you create another
  one; names are not unique.
- If the database interrupts a write, Core rolls it back and returns 503 `operation.unavailable`. An interrupted read
  returns 503 `evaluation.incomplete`.
- A timeout or a later successful retry does not tell you whether the first write took effect. Read the current state
  first.
- Completed writes can return safe warning codes. Show them to the user; a warning does not mean that the write failed.

## From REST to the Library

Each REST operation calls one Library operation through an API Platform state provider (reads) or processor (writes).
For example, `GET /account/programme-runs/{id}/export.ics` calls `PublicationExportsInterface::exportProgrammeRun`.
The [architecture](architecture.md#request-path) describes the complete path.
