<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Import;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Value\Identity;

/** A source-owned definition, memberships and optional descriptor-required canonical context. */
final readonly class ImportGraph
{
    public const int MAX_PARENTS = 1000;
    public const int MAX_ALIASES = 64;
    public const int MAX_MEDIA = 128;

    /** @var list<ImportPlacement> */
    public array $parents;
    /** @var list<ExternalKey> */
    public array $aliases;
    /** @var list<ImportMediaPlacement> */
    public array $media;

    /**
     * @param array<array-key, mixed> $parents
     * @param array<array-key, mixed> $aliases Additional bindings; absence never retires an alias
     * @param array<array-key, mixed> $media Explicit placements/removals; absence preserves all slots
     */
    public function __construct(
        public ImportPublication $item,
        array $parents = [],
        public ?ExternalKey $main = null,
        array $aliases = [],
        public ?ExternalKey $context = null,
        array $media = [],
    ) {
        if (!array_is_list($parents) || \count($parents) > self::MAX_PARENTS || !array_is_list($aliases)
            || \count(
                $aliases,
            ) > self::MAX_ALIASES) {
            throw new InvalidInput('import.graph_bounds');
        }
        $seen = [];
        foreach ($parents as $parent) {
            if (!$parent instanceof ImportPlacement) {
                throw new InvalidInput('import.invalid_placement');
            }
            $this->unique($parent->collection, $seen);
        }
        $seen = [];
        foreach ($aliases as $alias) {
            if (!$alias instanceof ExternalKey) {
                throw new InvalidInput('import.invalid_alias');
            }
            $this->unique($alias, $seen);
        }
        $this->parents = $parents;
        $this->aliases = $aliases;
        $this->media = $this->placements($media);
    }

    /** @param array<string, true> $seen */
    private function unique(ExternalKey $key, array &$seen): void
    {
        $encoded = json_encode([$key->entity, $key->scope, $key->externalId],
            \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        if (isset($seen[$encoded])) {
            throw new InvalidInput('import.duplicate_graph_key');
        }
        $seen[$encoded] = true;
    }

    /** @param array<array-key,mixed> $media
     * @return list<ImportMediaPlacement>
     */
    private function placements(array $media): array
    {
        if (!array_is_list($media) || \count($media) > self::MAX_MEDIA) {
            throw new InvalidInput('import.graph_bounds');
        }
        $seen = [];
        foreach ($media as $placement) {
            if (!$placement instanceof ImportMediaPlacement) {
                throw new InvalidInput('media.invalid_use');
            }
            $key = $placement->slot . '\0' . strtolower($placement->locale);
            if (isset($seen[$key])) {
                throw new InvalidInput('import.duplicate_media_slot');
            }
            $seen[$key] = true;
        }

        return $media;
    }

    public function sourceHash(Identity $source): string
    {
        $parents = [];
        foreach ($this->parents as $parent) {
            $parents[$parent->collection->document($source)] = [$parent->collection->tuple($source), $parent->position];
        }
        $aliases = [];
        foreach ($this->aliases as $alias) {
            $aliases[$alias->document($source)] = $alias->tuple($source);
        }
        ksort($parents, \SORT_STRING);
        ksort($aliases, \SORT_STRING);

        $parts = [
            'calendify.import-graph/1',
            bin2hex($this->item->sourceHash()),
            array_values($parents),
            $this->main?->tuple($source),
            array_values($aliases),
        ];
        if (null !== $this->context) {
            $parts[] = ['context' => $this->context->tuple($source)];
        }
        if ([] !== $this->media) {
            $media = array_map(static fn(ImportMediaPlacement $placement): array => $placement->fingerprint(),
                $this->media);
            usort($media, static fn(array $left, array $right): int => [$left[0], $left[1]] <=> [$right[0], $right[1]]);
            $parts[] = ['media' => $media];
        }

        return hash(
            'sha256',
            json_encode($parts, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
            true,
        );
    }
}
