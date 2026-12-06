<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Calendify\Core\Api\CalendifyApi;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\Dto\CollectionPatch;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Temporal\Value\Definition\RelativeTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Http\QuerySyntax;
use Calendify\Core\Module\Publishing\Http\Resource\AuthoredPatchInput;
use Calendify\Core\Module\Publishing\Http\Resource\AuthoredResource;
use Calendify\Core\Module\Publishing\Http\Resource\CategoriesInput;
use Calendify\Core\Module\Publishing\Http\Resource\CollectionPatchInput;
use Calendify\Core\Module\Publishing\Http\Resource\EntryPatchInput;
use Calendify\Core\Module\Publishing\Http\Resource\PeopleInput;
use Calendify\Core\Shared\Http\ApiContext;
use Calendify\Core\Shared\Http\EntityTags;
use Calendify\Core\Shared\Http\Resource\WriteAcknowledgement;
use Calendify\Core\Shared\Http\WriteState;
use LogicException;

/** @implements ProcessorInterface<mixed,AuthoredResource|WriteAcknowledgement> * Typed REST translation uses the two authored contracts and their concrete value objects; Core owns policy.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class AuthoredPatchProcessor implements ProcessorInterface
{
    public function __construct(private CalendifyApi $api, private ApiContext $context, private WriteState $state) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function process(
        mixed $data,
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): AuthoredResource|WriteAcknowledgement {
        if (!$data instanceof AuthoredPatchInput) {
            throw new InvalidInput('request.invalid');
        }
        QuerySyntax::validate($this->context->request(), ['locale'], allowBody: true);
        if ($this->context->request()->headers->has('If-None-Match')) {
            throw new InvalidInput('request.invalid');
        }
        $entry = match ($operation->getName()) {
            'calendify_entry_update' => true,
            'calendify_collection_update' => false,
            default => throw new LogicException('api.unsupported_authored_resource'),
        };
        if (($entry && !$data instanceof EntryPatchInput) || (!$entry && !$data instanceof CollectionPatchInput)) {
            throw new InvalidInput('request.invalid');
        }
        $actor = $this->context->actor(true);
        $id = Identity::fromString((string) ($uriVariables['id'] ?? ''));
        $locale = $this->context->request()->query->get('locale', 'en');
        $expectedVersion = EntityTags::expectedVersion(
            $this->context->request()->headers->get('If-Match'),
            'publication',
            $id,
        );
        if ($entry) {
            $patch = $this->entryPatch($data, $locale);
            $resource = $this->api->entries;
            $result = $resource->update($actor, $id, $expectedVersion, $patch);
        } else {
            $patch = $this->collectionPatch($data, $locale);
            $resource = $this->api->collections;
            $result = $resource->update($actor, $id, $expectedVersion, $patch);
        }
        $this->state->expose($result);
        $this->context->request()->attributes->set(
            '_calendify_content_location',
            $this->context->authoredLocation((string) $result->id, $operation->getClass()),
        );
        // Current read admission governs the response too; blind managers receive only safe state.
        $view = $resource->get($actor, $id, $patch->locale);
        if (null !== $view) {
            $this->context->request()->attributes->set(
                '_calendify_write_etag',
                EntityTags::aggregateTag('publication', $view->id, $view->version),
            );
            $representation = $operation->getClass() ?? throw new LogicException('api.missing_resource_class');

            return $representation::from($view, $result->warnings);
        }

        return new WriteAcknowledgement((string) $result->id, $result->version, $result->warnings);
    }

    /** Translate coupled entry fields without exposing arbitrary arrays to the Library API. */
    private function entryPatch(EntryPatchInput $data, string $locale): EntryPatch
    {
        $fields = get_object_vars($data);
        if (isset($data->timeSeries) && !isset($data->time)) {
            throw new InvalidInput('publication.invalid_patch');
        }
        $patch = $this->entryLocation(
            $data,
            $this->entryTime($data, $this->commonPatch($data, EntryPatch::in($locale))),
        );
        if (array_key_exists('website', $fields)) {
            $patch = null === $data->website ? $patch->withoutWebsite() : $patch->withWebsite($data->website);
        }
        if (isset($data->details)) {
            $patch = $patch->withContentDetails($data->details);
        }

        return $this->entryRelations($data, $patch);
    }

    /** Translate one inline, existing or explicitly cleared location. */
    private function entryLocation(EntryPatchInput $data, EntryPatch $patch): EntryPatch
    {
        $fields = get_object_vars($data);
        if (isset($data->location) && isset($data->locationId)) {
            throw new InvalidInput('location.ambiguous_input');
        }
        if (isset($data->location)) {
            $patch = $patch->withLocation($data->location->definition());
        } elseif (isset($data->locationId)) {
            $patch = $patch->withExistingLocation(Identity::fromString($data->locationId));
        } elseif (array_key_exists('location', $fields) || array_key_exists('locationId', $fields)) {
            $patch = $patch->withoutLocation();
        }

        return $patch;
    }

    /** Translate one fixed or relative time definition with its context. */
    private function entryTime(EntryPatchInput $data, EntryPatch $patch): EntryPatch
    {
        if (isset($data->time)) {
            $time = $data->time->definition();
            $series = isset($data->timeSeries) ? Identity::fromString($data->timeSeries) : null;
            $patch = $time instanceof RelativeTimeDefinition ? $patch->withRelativeTime(
                $time,
                $series,
                $data->time->timezone,
            ) : $patch->withFixedTime($time, $series, $data->time->timezone);
        }

        return $patch;
    }

    /** Translate shared initialized fields while retaining the concrete patch class.
     * @template T of EntryPatch|CollectionPatch
     *
     * @param T $patch
     *
     * @return T
     */
    private function commonPatch(AuthoredPatchInput $data, EntryPatch|CollectionPatch $patch): EntryPatch
    |CollectionPatch
    {
        $fields = get_object_vars($data);
        if (isset($data->title)) {
            $patch = $patch->withTitle($data->title);
        }
        if (array_key_exists('summary', $fields)) {
            $patch = null === $data->summary ? $patch->withoutSummary() : $patch->withSummary($data->summary);
        }
        if (array_key_exists('body', $fields)) {
            $patch = null === $data->body ? $patch->withoutBody() : $patch->withBody($data->body);
        }
        if (array_key_exists('payload', $fields)) {
            $patch = $patch->withPayload($this->context->payload($data->payload));
        }

        return $this->commonSettings($data, $patch);
    }

    /** Translate shared publication settings while retaining the concrete patch type.
     * @template T of EntryPatch|CollectionPatch
     *
     * @param T $patch
     *
     * @return T
     */
    private function commonSettings(AuthoredPatchInput $data, EntryPatch|CollectionPatch $patch): EntryPatch
    |CollectionPatch
    {
        $fields = get_object_vars($data);
        if (isset($data->visibility)) {
            $patch = $patch->withVisibility($data->visibility);
        }
        if (isset($data->state)) {
            $patch = $patch->withState($data->state);
        }
        if (isset($data->inheritanceMode)) {
            $patch = $patch->withInheritanceMode($data->inheritanceMode);
        }
        if (array_key_exists('categories', $fields)) {
            $patch = null === $data->categories
                ? $patch->withoutCategories()
                : $patch->withCategories(
                    (new CategoriesInput($data->categories))->selection(),
                );
        }

        if (array_key_exists('mainCollection', $fields)) {
            $patch = null === $data->mainCollection
                ? $patch->withoutMainCollection()
                : $patch->withMainCollection(
                    Identity::fromString($data->mainCollection),
                );
        }

        return $patch;
    }

    /** Translate optional people and relations. */
    private function entryRelations(EntryPatchInput $data, EntryPatch $patch): EntryPatch
    {
        $fields = get_object_vars($data);
        if (array_key_exists('people', $fields)) {
            $patch = null === $data->people
                ? $patch->withoutPeople()
                : $patch->withPeople(
                    (new PeopleInput($data->people))->selection(),
                );
        }
        if (array_key_exists('relations', $fields)) {
            $patch = null === $data->relations
                ? $patch->withoutRelations()
                : $patch->withRelations(
                    EntryPatchInput::relationsDefinition($data->relations),
                );
        }

        return $patch;
    }

    /** Translate only collection fields into its aggregate patch. */
    private function collectionPatch(CollectionPatchInput $data, string $locale): CollectionPatch
    {
        if ([] !== array_intersect(
            array_keys(get_object_vars($data)),
            ['time', 'timeSeries', 'location', 'locationId', 'people', 'website', 'details', 'relations'],
        )) {
            throw new InvalidInput('publication.invalid_patch');
        }
        $patch = $this->commonPatch($data, CollectionPatch::in($locale));
        if (isset($data->slug)) {
            $patch = $patch->withSlug($data->slug);
        }
        if (isset($data->propagateVisibility)) {
            $patch = $patch->withPropagateVisibility($data->propagateVisibility);
        }

        return $patch;
    }
}
