<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Import;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Publishing\Dto\ContentDetails;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Catalogue\PersonAssignment;
use Calendify\Core\Api\Temporal\Value\Definition\RelativeTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Type\ContextTimeInput;

/** One normalized publication definition. It never asserts complete source acquisition. */
final readonly class ImportPublication
{
    public const int MAX_FEED_UID_LENGTH = 512;

    public ExternalKey $key;

    /** @param array<array-key, mixed> $scope Ordered technical scope components */
    public function __construct(
        public string $entity,
        public string $technicalId,
        public PublicationDraft $draft,
        public ?string $feedUid = null,
        array $scope = [],
    ) {
        $this->key = new ExternalKey($entity, $technicalId, $scope);
        if (null !== $feedUid
            && ('' === $feedUid || !mb_check_encoding($feedUid, 'UTF-8')
                || mb_strlen(
                    $feedUid,
                    'UTF-8',
                ) > self::MAX_FEED_UID_LENGTH)) {
            throw new InvalidInput('import.invalid_identity');
        }
    }

    /** @return list<string|list<string>> */
    public function tuple(Identity $source): array
    {
        return $this->key->tuple($source);
    }

    public function sourceHash(): string
    {
        $draft = $this->draft;
        if ($draft->time instanceof ContextTimeInput) {
            throw new OperationFailed(
                'import.authored_time_requires_resolution',
                failureCode: 'import.authored_time_requires_resolution',
            );
        }
        if (null !== $draft->context || null !== $draft->contextTimezone) {
            throw new OperationFailed(
                'import.context_requires_resolution',
                failureKind: FailureKind::InvalidInput,
                failureCode: 'import.context_requires_resolution',
            );
        }

        $parts = [
            (string) $draft->publisher,
            $draft->type,
            $draft->locale,
            $draft->title,
            $draft->slug,
            $draft->payload,
            $draft->visibility,
            $draft->state,
            $draft->summary,
            $draft->body,
            $draft->time?->columns(),
            $draft->time?->sourceTimeVersion(),
            $this->feedUid,
        ];
        // Preserve the earlier baseline hash for unchanged default-only definitions.
        if (null !== $draft->details && $draft->details->columns() !== (new ContentDetails())->columns()) {
            $parts[] = ['contentDetails' => $draft->details->columns()];
        }
        if ($draft->time instanceof RelativeTimeDefinition) {
            $parts[] = ['relativeParameters' => $draft->time->parameters()];
        }
        $metadata = $this->editorialMetadata();
        if ([] !== $metadata) {
            $parts[] = ['editorialMetadata' => $metadata];
        }

        return hash(
            'sha256',
            json_encode($parts, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
            true,
        );
    }

    /** @return array<string,mixed> Non-default optional fields preserve earlier baseline hashes. */
    private function editorialMetadata(): array
    {
        return array_filter([
            'website' => $this->draft->website,
            'location' => $this->draft->location,
            'locationId' => null === $this->draft->locationId ? null : (string) $this->draft->locationId,
            'people' => null === $this->draft->people
                ? null
                : array_map(
                    static fn(PersonAssignment $entry): array => [(string) $entry->person, $entry->role],
                    $this->draft->people->entries,
                ),
            'categories' => null === $this->draft->categories
                ? null
                : array_map(
                    strval(...),
                    $this->draft->categories->entries,
                ),
        ], static fn(mixed $value): bool => null !== $value);
    }
}
