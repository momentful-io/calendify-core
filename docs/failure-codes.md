# Error codes

Every controlled Core failure implements `Calendify\Core\Api\Exception\Failure`. A failure has three levels of detail:

| Method | Content | Who uses it |
|---|---|---|
| `kind()` | One of ten `FailureKind` categories | Every client. Handle all ten. |
| `publicCode()` | A safe public code from the table below | Clients that need a more specific reaction. REST sends it as `code`. |
| `detailCode()` | An optional, more specific reason | Trusted PHP callers of the Library API only. REST does not send it. |

Do not show `getMessage()`, previous exceptions or detail codes to users. Map kinds and codes to your own text. The
[Library API](library-api.md#failures) and the [REST API](rest-api.md#errors) show complete handling examples.

## Failure kinds

| `FailureKind` | HTTP status | Meaning | Usual reaction |
|---|---:|---|---|
| `InvalidInput` | 422 | An input value is not valid | Show the affected `fields`; let the user correct the input |
| `Authentication` | 401 | The credentials are missing, not valid, expired or revoked | Sign in again |
| `AccessDenied` | 403 | The actor does not have the permission | Do not repeat the request |
| `NotFound` | 404 | The object does not exist, or the actor cannot read it | Treat both cases the same |
| `Precondition` | 412 | The supplied version is no longer current | Read the object again, then repeat the change |
| `RateLimited` | 429 | Too many attempts | Wait, then try again |
| `Conflict` | 409 | The current state does not allow the operation | Read the current state |
| `Unavailable` | 503 | A capability, the installation or a service is not available | Try again later; operators check the configuration |
| `Incomplete` | 503 | Core could not complete a read within its limits | Try again later; Core never returns a partial result as complete |
| `Internal` | 500 | Unexpected error | Report it with the correlation ID |

REST also uses HTTP 400, 405, 406, 413, 415, 428 and 431 for transport errors such as malformed syntax, a wrong media
type, a request body that is too large or a missing `If-Match` header.

## Public codes

Do not derive the HTTP status from the prefix of a code. For example, `account.unavailable` is a 503 service failure,
but `time.context_unavailable` is a 422 input failure.

The second column lists the Library API's `FailureKind` and the HTTP status used by REST. **HTTP layer** means
the REST adapter assigns that public code itself, for example when it rejects an oversized request body.

### General

| Code | Kind (HTTP) | Meaning |
|---|---|---|
| `request.invalid` | InvalidInput (422; 400 for malformed syntax) | An input value is not valid. `fields` names the affected fields, never their values. |
| `request.too_large` | HTTP layer (413) | The request body is larger than the accepted size. |
| `request.rate_limited` | RateLimited (429) | Too many attempts in a period. |
| `authentication.required` | Authentication (401) | The operation needs a signed-in account. REST also returns this code when required credentials are missing. |
| `authentication.invalid` | Authentication (401) | The credentials are not valid, have expired or were revoked. |
| `access.denied` | AccessDenied (403) | The actor does not have the permission for this operation. |
| `resource.not_found` | NotFound (404) | The object does not exist, or the actor cannot read it. Core does not tell these cases apart. |
| `write.precondition_required` | HTTP layer (428) | A conditional write needs `If-Match` with the current ETag. |
| `write.precondition_failed` | Precondition (412) | The supplied version or ETag is no longer current. |
| `write.conflict` | HTTP layer (409) | A write conflicted with another change, for example after the `If-Match` check. Read the object again before retrying. |
| `operation.refused` | Conflict (409) | The current state does not allow the operation. |
| `operation.unavailable` | Unavailable (503) | The database interrupted a write, and Core rolled it back. Read the current state before you repeat the write. |
| `evaluation.incomplete` | Incomplete (503) | A read was interrupted or exceeded its evaluation limits. Core returns no partial result. |
| `capability.unavailable` | Unavailable (503) | The capability is not enabled or not configured in this installation. |
| `installation.unavailable` | Unavailable (503) | The installation is not ready, for example because the schema is missing or a time-data upgrade or maintenance is necessary. |
| `security.unavailable` | Unavailable (503) | The security configuration, for example a signing key, is not valid or not available. |
| `account.unavailable` | Unavailable (503) | Account data is temporarily not available. |
| `internal.error` | Internal (500) | Unexpected error. The response contains no details; use the correlation ID to find the log entry. |

### Accounts

| Code | Kind (HTTP) | Meaning |
|---|---|---|
| `captcha.invalid_or_expired` | InvalidInput (422) | The CAPTCHA answer is wrong, or the challenge has expired. |
| `profile.address_fixed` | Conflict (409) | A profile address cannot change after it is set. |
| `profile.address_unavailable` | Conflict (409) | Another account already uses this profile address. |

### Publishing and time

| Code | Kind (HTTP) | Meaning |
|---|---|---|
| `relation.later_start_required` | InvalidInput (422) | The related event must start later than the event that it follows. |
| `relation.single_absolute_start_required` | InvalidInput (422) | An event relation needs events with exactly one fixed start. |
| `time.context_not_enabled` | InvalidInput (422) | The collection does not resolve times from a context, so it does not accept context time input. |
| `time.context_unavailable` | InvalidInput (422) | The collection has no time context. |
| `time.context_ambiguous` | InvalidInput (422) | The time context has no single start, for example because it recurs. |
| `time.context_occurrence_unavailable` | InvalidInput (422) | The relative time has no occurrence in the time context. |
| `time.context_timezone_required` | InvalidInput (422) | A time zone is necessary to resolve the time from the context. |

### Exports

| Code | Kind (HTTP) | Meaning |
|---|---|---|
| `export.limit_exceeded` | InvalidInput (422) | The complete export has more items than the configured limit. Narrow the scope. |
| `export.scope_bounds_required` | InvalidInput (422) | This export needs explicit `dateFrom` and `dateUntil` values. |

### Imports

| Code | Kind (HTTP) | Meaning |
|---|---|---|
| `import.source_conflict` | Conflict (409) | The source key is already registered with a different format. |
| `import.publisher_mismatch` | Conflict (409) | The item belongs to a different publisher than the import source. |
| `import.feed_uid_conflict` | Conflict (409) | The item has a different feed UID than its existing mapping. |
| `import.local_edit_conflict` | Conflict (409) | The target was edited after the last import. Resolve the conflict before the import changes it. |
| `import.alias_conflict` | Conflict (409) | The external key is already bound to a different target. |
| `import.unresolved_reference` | Conflict (409) | The import refers to an external item that has no mapping yet. |
| `import.authored_time_requires_resolution` | Conflict (409) | An update supplies a context time for an existing item. It needs an explicit resolution. |
| `import.context_requires_resolution` | InvalidInput (422) | The item has a time context or context time zone, which this import cannot resolve. |
| `import.context_change_requires_resolution` | Conflict (409) | The time context of the item changed. It needs an explicit resolution. |

## Detail codes

`detailCode()` gives a more specific reason at the place where Core refused the operation, for example
`time.invalid_window` (the requested date window is wrong or too wide) or `account.username_unavailable`. A trusted
PHP host can use a detail code to show a precise message or to mark a form field. When a failure has no specific reason,
`detailCode()` returns the public code.

- Detail codes are not sent over REST.
- There is no complete list, and the set is not stable. During the 0.0.x alpha, Core can add, rename or remove detail
  codes. Handle only the codes that your application needs, and use `kind()` and `publicCode()` for all other
  failures.
- To find where a detail code comes from, search the source for its literal value. The tests show which input causes
  it.
- Some failures are technical diagnostics, for example of the configuration, an installed extension or the database.
  They have the kind `Internal` or `Unavailable`. Operators correct the cause; applications handle the kind.
