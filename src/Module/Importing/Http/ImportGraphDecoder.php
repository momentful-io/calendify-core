<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing\Http;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Extension\Contract\Import\ExternalKey;
use Calendify\Core\Extension\Contract\Import\ImportGraph;
use Calendify\Core\Extension\Contract\Import\ImportMediaPlacement;
use Calendify\Core\Extension\Contract\Import\ImportPlacement;
use Calendify\Core\Extension\Contract\Import\ImportPublication;
use Calendify\Core\Module\Media\Http\Resource\MediaUseInput;
use Calendify\Core\Module\Publishing\Http\Resource\CreatePublicationInput;
use Calendify\Core\Shared\Http\ApiContext;
use stdClass;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;

/** Closed HTTP graph grammar; ordinary publication conversion and all domain validation are shared. */
final readonly class ImportGraphDecoder
{
    public function __construct(private DenormalizerInterface $serializer) {}

    public function decode(mixed $input, mixed $original, string $format): ImportGraph
    {
        $graph = $this->object(
            $input,
            [
                'entity',
                'externalId',
                'scope',
                'publication',
                'feedUid',
                'parents',
                'main',
                'aliases',
                'context',
                'media',
            ],
        );
        $key = $this->key(array_intersect_key($graph, array_flip(['entity', 'externalId', 'scope'])), $format);
        $definition = $this->object($graph['publication'] ?? null);
        $payload = $definition['payload'] ?? null;
        if ('json' === $format) {
            $payload = $original instanceof stdClass && ($original->publication ?? null) instanceof stdClass
                ? ($original->publication->payload ?? null) : null;
        }
        $publication = $this->serializer->denormalize(
            $definition,
            CreatePublicationInput::class,
            $format,
            ['allow_extra_attributes' => false],
        );
        $draft = $publication->draft(ApiContext::payloadObject($payload));
        $parents = $this->placements($graph['parents'] ?? [], $format);
        $aliases = array_map(fn(mixed $alias): ExternalKey => $this->key($alias, $format),
            self::items($graph['aliases'] ?? [], $format));
        $uid = $graph['feedUid'] ?? null;
        if (null !== $uid && !\is_string($uid)) {
            throw new InvalidInput('request.invalid');
        }

        return new ImportGraph(
            new ImportPublication($key->entity, $key->externalId, $draft, $uid, $key->scope),
            $parents,
            isset($graph['main']) ? $this->key($graph['main'], $format) : null,
            $aliases,
            isset($graph['context']) ? $this->key($graph['context'], $format) : null,
            $this->media($graph['media'] ?? [], $format),
        );
    }

    /** @param list<string>|null $keys
     * @return array<string,mixed>
     */
    private function object(mixed $value, ?array $keys = null): array
    {
        if (!\is_array($value) || array_is_list($value)
            || (null !== $keys
                && [] !== array_diff(
                    array_keys($value),
                    $keys,
                ))) {
            throw new InvalidInput('request.invalid');
        }

        return $value;
    }

    private function key(mixed $value, string $format): ExternalKey
    {
        $key = $this->object($value, ['entity', 'externalId', 'scope']);
        if (!\is_string($key['entity'] ?? null) || !\is_string($key['externalId'] ?? null)) {
            throw new InvalidInput('request.invalid');
        }
        $scope = $key['scope'] ?? [];
        if ('xml' === $format && \is_string($scope)) {
            $scope = [$scope];
        }
        if (!\is_array($scope)) {
            throw new InvalidInput('request.invalid');
        }

        return new ExternalKey($key['entity'], $key['externalId'], $scope);
    }

    /** @return list<ImportPlacement> */
    private function placements(mixed $input, string $format): array
    {
        $parents = [];
        foreach (self::items($input, $format) as $parent) {
            $parent = $this->object($parent, ['collection', 'position']);
            $position = $parent['position'] ?? 0;
            if ('xml' === $format && \is_string($position) && preg_match('/\A-?(?:0|[1-9][0-9]{0,9})\z/', $position)) {
                $position = (int) $position;
            }
            if (!\is_int($position)) {
                throw new InvalidInput('request.invalid');
            }
            $parents[] = new ImportPlacement($this->key($parent['collection'] ?? null, $format), $position);
        }

        return $parents;
    }

    /** XML represents a single repeated element without a surrounding JSON array.
     * @return list<mixed>
     */
    public static function items(mixed $items, string $format): array
    {
        if ('xml' === $format && \is_array($items) && !array_is_list($items)) {
            $items = [$items];
        }
        if (!\is_array($items) || !array_is_list($items) || \count($items) > 1000) {
            throw new InvalidInput('request.invalid');
        }

        return $items;
    }

    /** @return list<ImportMediaPlacement> */
    private function media(mixed $input, string $format): array
    {
        $result = [];
        foreach (self::items($input, $format) as $entry) {
            $entry = $this->object($entry, ['slot', 'locale', 'asset', 'assetVersion', 'alt', 'caption', 'crop']);
            foreach (['slot', 'locale', 'asset', 'assetVersion', 'alt', 'caption'] as $key) {
                if (isset($entry[$key]) && !\is_string($entry[$key])) {
                    throw new InvalidInput('request.invalid');
                }
            }
            if (!isset($entry['slot'], $entry['locale'])) {
                throw new InvalidInput('request.invalid');
            }
            if (isset($entry['asset'])) {
                $value = $this->serializer
                    ->denormalize($entry, MediaUseInput::class, $format, ['allow_extra_attributes' => false])->value();
                $result[] = new ImportMediaPlacement(
                    $value->slot,
                    $value->text->locale,
                    $value->asset,
                    $value->assetVersion,
                    $value->text->alt,
                    $value->text->caption,
                    $value->crop,
                );
            } else {
                $this->requireRemoval($entry);
                $result[] = new ImportMediaPlacement($entry['slot'], $entry['locale']);
            }
        }

        return $result;
    }

    /** @param array<string,mixed> $entry */
    private function requireRemoval(array $entry): void
    {
        if (isset($entry['assetVersion']) || isset($entry['alt']) || isset($entry['caption'])
            || isset($entry['crop'])) {
            throw new InvalidInput('media.invalid_use');
        }
    }
}
