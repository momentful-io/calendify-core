# Export calendar events as CSV

This extension turns calendar occurrences into CSV. Core selects the events the caller may read and calculates
their dates. The formatter chooses the columns and writes one row per occurrence.

## Try it locally

Use the Calendify Core source checkout. Composer distribution archives omit `examples/`. Open a terminal in the
`calendify-core` directory containing `composer.json`. With PHP 8.4+ and Composer 2, install the dependencies once
and run the formatter on one sample event. The script uses sample data in
memory. [Development requirements](../../docs/contributing.md#development-setup)

```sh
composer install
php examples/csv-export/try.php
```

```csv
uid,title,shape,start_date,end_date_exclusive,start_utc,end_utc,status,type_available
walk-1,"Garden walk",date,2028-04-10,2028-04-11,,,,1
```

The walk takes place on 10 April. The exclusive end date is the following day. Pass a different title to see how
the formatter keeps a comma inside one quoted cell.

```sh
php examples/csv-export/try.php 'Birds, bees'
```

The second row now starts with `walk-1,"Birds, bees",date`. The example's PHPUnit tests check quoting,
dates and what happens if writing or reading the CSV buffer fails.
[Sample input](try.php) · [Formatter tests](tests/CsvFormatterTest.php)

```sh
vendor/bin/phpunit --testdox examples/csv-export/tests
```

## Build your own export format

1. **Declare the format.** Implement `PublicationFormatter`. Its `formats()` method maps a unique key to its media
   type. Here the key is `csv` and the media type is
   `text/csv; charset=utf-8`. [Contract](../../src/Extension/Contract/Export/PublicationFormatter.php)
2. **Choose the output.** In `format()`, read the events in the `AuthorizedExportSnapshot`. The CSV implementation
   writes a header, then the matching fields for each event. It returns a `FormattedPublication` containing the
   completed body, media type, extension, date window and event count. [CsvFormatter](src/CsvFormatter.php)
3. **Register and request your format.** Tag your service with `calendify.export_formatter` and enable exports in
   the host. Pass its format key to `PublicationExportsInterface::exportCollection()`. The example registers CSV
   alongside the supplied ICS, RSS and Atom formatter. Each key must have exactly one
   provider. [Service definitions](services.php)

**Try adding a column.** The sample event in `try.php` has a location. Append `'location'` to the header array in
`CsvFormatter::format()` and `$event->location ?? ''` to the event row at the same position. Run
`php examples/csv-export/try.php` again. The new column should contain `"Garden gate"`. If you keep it, update
`CsvFormatterTest.php` to expect ten columns and an empty location for its sample event.

To make a second CSV layout alongside this one, copy `CsvFormatter` into your application as
`src/Export/WorkshopCsvFormatter.php` with the namespace `App\Export` and class name `WorkshopCsvFormatter`.
Use `workshop.csv` in `formats()`, in the check at the start of `format()` and in the export request.
Keep the `text/csv; charset=utf-8` media type and `csv` file extension. To try your class on the same event,
change the `use` and `require` for the formatter in `try.php` to load the new class, then change the last line to

```php
echo (new WorkshopCsvFormatter())->format($snapshot, 'workshop.csv')->body;
```

## Export from a Symfony application

Use a Symfony test application with Core installed and its own database. In the application's `config/services.php`
callback, set `$corePath` to the absolute path of your Core source checkout and import the example.
[Core installation](../../docs/installation.md)

```php
$corePath = '/absolute/path/to/calendify-core';
$container->import($corePath.'/examples/csv-export/services.php');
```

Create a public, published calendar and a public, published event dated `FixedTimeDefinition::date('2028-04-10')`.
Attach the event to the calendar with `CollectionApiInterface::attach()`. In your application, inject
`PublicationExportsInterface` as `$exports` and use the calendar's `Identity` as `$publicCalendar`.
Load `invoke.php` with `require` to get the function that requests both formats. [Invocation](invoke.php)

```php
$corePath = '/absolute/path/to/calendify-core';
$export = require $corePath.'/examples/csv-export/invoke.php';
$files = $export($exports, $publicCalendar);
echo $files['csv']->body;
```

The function asks Core for 1 April up to, but excluding, 1 May 2028. Both files cover the same window and have the
same `eventCount`. With this calendar you should see a header and one data row in CSV.

## Download the CSV over HTTP

To serve the file from your application, also import the example in its route
configuration. [Route definition](routes.php)

```php
$corePath = '/absolute/path/to/calendify-core';
$routes->import($corePath.'/examples/csv-export/routes.php');
```

Use the same checkout path in this callback. Rebuild the application's cache, then make this request with the public
calendar's UUID.

```text
GET /examples/calendars/<public-uuid>/export.csv?dateFrom=2028-04-01&dateUntil=2028-05-01
```

The example controller requests CSV from the Library API with anonymous access. It returns the file after the export
succeeds. Only public, readable events appear. The default window is April 2028. For authenticated downloads, pass
the actor from your host's trusted authentication flow. [ExportController](src/ExportController.php)

The Library operation checks whether Core may serve the request. To apply the host's request subscriber to this
route too, include both `calendify_` and `example_` in `serving_admission.route_prefixes`. In your host's exception
handler, map `Failure` to an HTTP status and return the safe public code with your correlation ID.
[Serving admission](../../docs/installation.md#rest-api) · [HTTP error mapping](../../docs/rest-api.md#errors)

<details>
<summary>Example HTTP status mapping for a host exception handler</summary>

```php
use Calendify\Core\Api\Exception\Value\FailureKind;

$status = match ($failure->kind()) {
    FailureKind::InvalidInput => 422,
    FailureKind::Authentication => 401,
    FailureKind::AccessDenied => 403,
    FailureKind::NotFound => 404,
    FailureKind::Precondition => 412,
    FailureKind::RateLimited => 429,
    FailureKind::Conflict => 409,
    FailureKind::Unavailable, FailureKind::Incomplete => 503,
    FailureKind::Internal => 500,
};
// Return only the safe $failure->publicCode() and your normal correlation ID.
```

</details>

## Export limits and output details

For a format such as CSV, `exports.additional_format_items` defaults to 1,000. Try setting it to 1 and exporting
two events. Core reports `export.limit_exceeded` before producing a file. A format/type entry in `exports.limits`
takes precedence over the format's default, which takes precedence over the general limit. Use `null` to remove that
count limit. The installation guide also lists the limits for ICS, RSS and
Atom. [Export limits](../../docs/installation.md#export-limits)

Core supplies stable event UIDs. Each CSV row represents one occurrence, while ICS can express a recurring set as a
rule. The formatter preserves civil dates and uses separate columns for UTC instants. Missing end values stay empty.
It uses `fputcsv` to quote fields and prefixes titles starting with a spreadsheet formula marker with an apostrophe.
Choose an explicit cell policy if you need lossless interchange. A buffer error discards the incomplete output.

The supplied ICS, RSS and Atom formatter also needs a canonical link factory. The example maps an identity and its
resource kind (`content`, `collection`, `programme_run` or `agenda`) to `https://calendar.example/<kind>/<uuid>`.
For example, the ICS event URL is `https://calendar.example/content/<public-uuid>`. Core writes these URLs into the
output. Replace them with routes your application serves. A programme run belongs to its owner. An agenda identifies
the account, or the account and its selected context. Use private, authenticated links and delivery for these two
kinds. Personal RSS and Atom headers include the mapped URL, and Atom includes the private source UUID in its feed ID.
[CanonicalLinks](src/CanonicalLinks.php) · [Export format registration](../../docs/extensions.md#export-formats)
