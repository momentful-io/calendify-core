# A learning programme and its lessons

This extension adds a learning programme with a course label and a learning objective. Its lessons can be
`beginner` or `advanced`. Each learner chooses a start date for the programme, and Core uses it to calculate
the dates of the lessons. Try the entry to decide what makes a lesson valid, or jump to the
[collection exercise](#build-your-own-collection-type) to decide which entries a programme accepts.

## Try it locally

Use the Calendify Core source checkout. Composer distribution archives omit `examples/`. Open a terminal in the
`calendify-core` directory containing `composer.json`. With PHP 8.4+ and Composer 2, install the dependencies once
and run the example. The script uses sample data in
memory. [Development requirements](../../docs/contributing.md#development-setup)

```sh
composer install
php examples/content-type/try.php
```

The script calls `LessonType::validate()` for two lessons on day zero of a programme. Both omit the summary.

```text
beginner -> OK
advanced -> lesson.advanced_summary_required
```

Supply a summary and both lines should end in `OK`.

```sh
php examples/content-type/try.php 'Compare two observations.'
```

The script uses `PublicationDraft::forType()` to build the payload from the provider and the sample fields. In an
application, Core also checks permissions and the JSON Schema before saving a lesson. [Source of the demo](try.php)

## Build your own entry type

Start from `src/LessonType.php` and `schema/lesson.json` for a new entry in your application or Composer package.
Give the class your own name and namespace and point its `schemas()` method to your schema file.

1. **Define the fields.** The lesson schema lists the allowed values of `difficulty`. Set `$id` and
   `properties.schema.const` in your schema to the same value as `payloadSchema` in your type descriptor.
   `PublicationDraft::forType()` writes that ID into each draft. [Lesson schema](schema/lesson.json)
2. **Implement the provider.** `LessonType` implements `ContentTypeProvider`. Its `describe()` method names the type
   (`example.lesson`), its family (`PublicationKind::Entry`), the schema and the create, manage and publish actions.
   `schemas()` supplies the schema document. In `validate()`, check rules that depend on several fields, such as a
   summary being required for an advanced lesson. Return `[]` on success or a list of `Violation` objects naming
   the problems and fields. [LessonType](src/LessonType.php)
3. **Register the provider and grant its actions.** Give your type and actions unique keys and tag the provider
   service with `calendify.type`. Then give the author's role the actions for this type.
   [Service definitions](services.php) · [Register and authorize](#register-and-authorize)

**Try changing the rule.** In `LessonType::validate()`, make an advanced lesson require a summary of at least ten
characters. Check `mb_strlen(trim($draft->summary ?? '')) < 10` and use `lesson.summary_too_short` as the violation
code. Run `php examples/content-type/try.php Short`. The beginner lesson should pass and the advanced lesson should
print your new code.

To try an entry class of your own, update the `use`, `require` and `new LessonType()` in `try.php` to load and
instantiate your class. Pass values for the fields in your schema to `PublicationDraft::forType()`.

## Build your own collection type

A collection has two rules to write. `validate()` checks the collection's own fields, such as a programme's label
and objective. `validateMember()` decides whether a particular entry can be attached at the requested position.
Try the membership rule on its own. From the `calendify-core` directory, after `composer install`, run

```sh
php examples/content-type/try-collection.php
```

```text
beginner lesson -> OK
advanced lesson -> OK
calendar event -> learning.relative_lesson_required
```

The script tries each entry separately at position 1. Both lessons take place relative to the learner's start.
The calendar event has a fixed date. The programme accepts only entries of type `example.lesson` with relative
time. [Source of the demo](try-collection.php)

1. **Describe your collection.** Implement `CollectionTypeProvider`. In `describe()`, set `PublicationKind::Collection`,
   your type key, schema ID and create, manage and publish actions. Supply the collection's JSON Schema from
   `schemas()` and check any additional field rules in
   `validate()`. [LearningProgrammeType](src/LearningProgrammeType.php) · [Programme schema](schema/learning-programme.json)
2. **Choose which members it accepts.** This programme declares `example.lesson` in `dependencies` so Core can check
   that the lesson provider is installed. When your application calls `attach()`, Core passes the placement and a
   `MemberValidationContext` with the child's type, time shapes and payload to `validateMember()`. Return `[]` to
   accept the placement or a list of `Violation` objects to refuse it. If you rename the lesson type, use its new
   key in both `dependencies` and
   `validateMember()`. [Collection contract](../../src/Extension/Contract/Type/CollectionTypeProvider.php)
3. **Enable the capabilities you need.** This programme sets `personallyStartable: true` so each learner can start
   their own run. The placement's `position` controls display order. A lesson's relative day controls its date.
   Register your collection provider with `calendify.type` and grant its actions just as for an entry.
   [Descriptor options](../../docs/extensions.md#type-descriptor) · [Register and authorize](#register-and-authorize)

**Try reserving position 1 for beginners.** Open `src/LearningProgrammeType.php`. In `validateMember()`, add this
after the existing type and time check, just before the final `return [];`. At that point the child is a lesson, so
you can read its `difficulty`.

```php
$lesson = json_decode($context->childPayload, true, flags: \JSON_THROW_ON_ERROR);
if (1 === $draft->position && 'beginner' !== $lesson['data']['difficulty']) {
    return [new Violation('learning.beginner_first', 'position', 'example.learning.beginner_first')];
}
```

Run `php examples/content-type/try-collection.php` again. The advanced lesson now prints `learning.beginner_first`.
Change `position: 1` to `position: 2` in the script and rerun it. The advanced lesson is accepted there.

For a collection of your own, load your class in `try-collection.php`, give it its own fields in the programme
draft and choose candidate entries to try. You can group entry types already installed in your application.

## Register and authorize

To save a programme and start it for a learner, use a Symfony test application with Core installed, native accounts
enabled and its own test database. In the application's `config/services.php` callback, set `$corePath` to the
absolute path of your Core source checkout and import the example
files. [Installation and configuration](../../docs/installation.md)

```php
$corePath = '/absolute/path/to/calendify-core';
$container->import($corePath.'/examples/content-type/services.php');
$container->import($corePath.'/examples/content-type/roles.php');
// Include this to read the learner's dated lessons in the personal stream.
$container->import($corePath.'/examples/content-type/personal-reader.php');
```

The example's services file loads the two provider classes explicitly. In your own package, use Composer PSR-4
autoloading. If you import the personal reader, set `CALENDIFY_CALENDAR_CURSOR_KEY` to a secret of 32 - 128 bytes.

**Setting `access.roles` replaces the whole role map.** The example contains all four built-in roles and adds
`example.learning_author` with the six actions declared by the two types. If your application defines other roles,
include them too. Keep `roles.manage` on
`calendify.administrator`. [Example role map](roles.php) · [Core roles](../../docs/installation.md#roles)

From the **application** directory, rebuild the container and synchronize the roles. The last command lists the
registered actions. Look for `example.lesson.create`.

```sh
php bin/console cache:clear
php bin/console calendify:setup install
php bin/console calendify:roles actions
```

In your test application, inject `Calendify\Core\Api\CalendifyApi` as `$api`. Load the example with `require` to
get its `grant` and `create` functions. You need an administrator with `roles.manage`, a signed-in author and the
identity of a publisher the author owns. The personal start uses `capabilities.programme_starts` (on by default).
After granting the role, sign in again with the author's login and `ClientAddress` to get an actor with current
permissions. [Getting the actor](../../docs/index.md#get-the-actor)

```php
$corePath = '/absolute/path/to/calendify-core';
$example = require $corePath.'/examples/content-type/invoke.php';
$example['grant']($api->operations->roleAssignments, $administrator, $author->id, $publisher);
$author = $api->authentication->browserSessions->password($username, $password, $address)->actor;
$created = $example['create']($api->collections, $api->entries, $api->programmeRuns, $author, $publisher);
$programme = $api->collections->get(null, $created['programme']);
$lesson = $api->entries->get(null, $created['lessons'][0]);
```

The grant applies to this publisher. The `create` function saves the programme and its two lessons, attaches each
lesson, then starts the author's run. Each write commits separately. When attaching the second lesson, the function
passes the collection version returned by the first write. [Full sequence of Library calls](invoke.php)

## See when the lessons take place

The first lesson starts on day 0 and the second on day 2. The sample run starts on 10 April 2028 in `Europe/Lisbon`.
With the personal reader enabled, read the author's stream for April and print the dates belonging to this run.

```php
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;

$after = null;
do {
    $page = $api->personalStream->read($author, new OccurrenceQuery('2028-04-01', '2028-05-01',
        timezone: 'Europe/Lisbon', after: $after));
    foreach ($page->items as $item) {
        if ((string) $item->target->run === (string) $created['run']->id) {
            echo $item->time->startDate, ' to ', $item->time->endDate, PHP_EOL;
        }
    }
    $after = $page->nextCursor;
} while (null !== $after);
```

```text
2028-04-10 to 2028-04-11
2028-04-12 to 2028-04-13
```

The end dates are exclusive, so the two lessons fall on 10 and 12 April. Each item also identifies the lesson and its
placement. A second learner can start the same programme with their own actor, run UUID, start date and timezone.
Core calculates dates for that learner using the same lesson definitions.

## Check the rules in the application

- Try creating the programme before granting `example.learning_author`. Core should deny the write.
- With the grant in place, submit `"difficulty":"expert"`. The JSON Schema rejects it with the detail code
  `payload.invalid`. An advanced lesson that omits its summary reaches the provider's validation rule instead.
- Give a lesson a fixed date. Its provider requires a relative date. Try attaching an ordinary event to the programme
  and its membership rule should reject the event.

Handle failures through the public `Failure` interface. Use `kind()` for control flow, `publicCode()` for the
client and `detailCode()` to inspect the specific refusal in trusted code. [Library API](../../docs/library-api.md)
