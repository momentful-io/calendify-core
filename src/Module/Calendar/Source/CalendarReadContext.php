<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Source;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\PersonalUse\Configuration\StreamProfile;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Value\Paging\PaginationPolicy;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Calendar\Persistence\OccurrenceMetadataQueries;
use Calendify\Core\Module\Publishing\Time\SeriesSnapshot;
use Calendify\Core\Shared\Time\TimeDataVersion;
use Doctrine\DBAL\Connection;
use HashContext;
use LogicException;

/** One successful read's stable dependency digest; never an authorization token.
 * Current actor/source/policy DTOs are the state this one cursor context must bind.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final class CalendarReadContext
{
    private const string PREPARATION_CONTEXT = 'read-preparation/1';

    private HashContext $hash;
    private ?HashContext $binding = null;
    private ?HashContext $preparationPrefix = null;
    private bool $preparationUsed = false;
    private ?AccountAuthority $account = null;
    private bool $bound = false;
    /** @var array<string, true> */
    private array $publications = [];
    /** @var array<string, true> */
    private array $reasons = [];
    /** @var array<string, string> */
    private array $publishers = [];
    private readonly CalendarReadMetadata $metadata;

    public function __construct(
        private readonly OccurrenceMetadataQueries $occurrenceMetadataQueries,
        private readonly bool $compact = false,
        ?Connection $metadataConnection = null,
        private bool $sourceContext = true,
        public readonly ?ReadPolicy $policies = null,
        public readonly ?StreamProfile $streamProfile = null,
    ) {
        $this->hash = hash_init('sha256');
        $this->metadata = new CalendarReadMetadata(
            occurrenceMetadataQueries: $this->occurrenceMetadataQueries,
            connection: $metadataConnection,
        );
    }

    public function bind(?AuthenticatedAccount $actor, ?AccountAuthority $account): void
    {
        if ($this->preparationUsed) {
            throw new LogicException('reader.preparation_state');
        }
        $this->account = $account;
        $this->bound = true;
        $client = $account?->client;
        $actions = $client->actions ?? [];
        sort($actions, \SORT_STRING);
        $this->hashValues('actor', [
            null === $actor ? null : (string) $actor->id,
            $actor?->securityVersion,
            null === $client ? null : (string) $client->credential,
            $client?->publisher,
            $client?->publication,
            $actions,
        ]);
        $this->binding = hash_copy($this->hash);
    }

    /** @param list<mixed> $values */
    private function hashValues(string $kind, array $values): void
    {
        $encoded = json_encode([$kind, $values],
            \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        hash_update($this->hash, $encoded . "\n");
    }

    /** A live cursor binds query/order/authority, while strict pagination also binds source context. */
    public function cursorContext(PaginationPolicy $policy): self
    {
        if (null === $this->binding || null !== $this->preparationPrefix) {
            throw new LogicException('reader.context_not_bound');
        }
        $context = clone $this;
        $context->sourceContext = true;
        $context->hash = hash_copy(PaginationPolicy::LiveKeyset === $policy ? $this->binding : $this->hash);
        if (null !== $this->streamProfile) {
            $context->append('stream-profile', [$this->streamProfile->describe()]);
        }
        $context->append('pagination', [$policy->value, 'viewer-start/1']);
        $context->append('time-environment', [(new TimeDataVersion())->current()]);

        return $context;
    }

    /** @param list<mixed> $values Core-normalized typed values, never a caller verdict */
    public function append(string $kind, array $values): void
    {
        if ($this->sourceContext) {
            $this->hashValues($kind, $values);
        }
    }

    /** Whether this operation actually needs full-source semantic cursor dependencies. */
    public function capturesSource(): bool
    {
        return $this->sourceContext;
    }

    /** @param array<string, mixed> $row Already authorized metadata only */
    public function publication(array $row, bool $displayPublisher = false): void
    {
        if ($displayPublisher) {
            $this->publishers['p' . $row['publisher_id']] = (string) $row['publisher_id'];
        }
        $key = 'p' . $row['id'];
        if (isset($this->publications[$key])) {
            return;
        }
        $this->publications[$key] = true;
        $this->metadata->record($row);
        if (!$this->sourceContext) {
            return;
        }
        $fields = [];
        foreach (
            [
                'id',
                'publisher_id',
                'kind',
                'type_key',
                'state',
                'visibility',
                'moderation_state',
                'version',
                'access_version',
                'default_locale',
                'canonical_schedule_id',
                'context_content_id',
                'event_status',
                'spoken_locale',
            ] as $field
        ) {
            $fields[] = null === $row[$field] ? null : (string) $row[$field];
        }
        if ($this->compact) {
            $this->appendPublication((string) $row['public_uuid'], $fields);
        } else {
            $this->append('publication', [bin2hex((string) $row['public_uuid']), $fields]);
        }
    }

    /**
     * Private record1: UUID16, field count, then null0 / short length+1 / long255+length32.
     * Its marker cannot occur at the start of JSON or native-digest records.
     *
     * @param list<string|null> $fields The same ordered, Core-normalized metadata as the canonical context
     */
    private function appendPublication(string $uuid, array $fields): void
    {
        if (16 !== \strlen($uuid)) {
            throw new LogicException('reader.invalid_context_identity');
        }
        $encoded = "\x01" . $uuid . pack('N', \count($fields));
        foreach ($fields as $value) {
            if (null === $value) {
                $encoded .= "\0";
                continue;
            }
            $length = \strlen($value);
            $encoded .= ($length < 254 ? \chr($length + 1) : "\xff" . pack('N', $length)) . $value;
        }
        hash_update($this->hash, $encoded);
    }

    /** @return array<string, mixed> Previously admitted metadata; ordinary reads hold no SQL source locks */
    public function metadata(Identity $id): array
    {
        return $this->metadata->require($id);
    }

    /** Native rank/override selection needs only already admitted identity and access revision.
     * @return array{id:string,public_uuid:string,access_version:string}
     */
    public function metadataKey(Identity $id): array
    {
        return $this->metadata->key($id);
    }

    /** @param list<Identity> $publications Root and selected page, within the operation-local source read */
    public function prepareMetadata(array $publications): void
    {
        $this->metadata->prepare($publications);
    }

    /**
     * @param list<array<string, mixed>> $rows Selected authorized metadata, already covered by the complete source digest
     * @param list<string> $publishers Complete current display-publisher scope
     */
    public function preparedMetadata(array $rows, array $publishers): void
    {
        foreach ($rows as $row) {
            $this->metadata->record($row);
        }
        foreach ($publishers as $publisher) {
            $this->publishers['p' . $publisher] = $publisher;
        }
    }

    /** Bounded authoritative fallback consumption within the caller's source context.
     * Ordinary reads remain autocommit and hold no SQL source locks.
     * The streaming source digest is retained, while display metadata for discarded candidates is released.
     */
    public function releaseBatchMetadata(): void
    {
        $this->publications = $this->reasons = $this->publishers = [];
        $this->metadata->clear();
    }

    /** Already admitted native rows, captured once with the caller's required field projection.
     * @param list<array<string,mixed>> $rows
     */
    public function captureNativeMetadata(array $rows, bool $export): void
    {
        foreach ($rows as $row) {
            if ($export) {
                $this->metadata->retain($row);
            } else {
                $this->metadata->record($row);
            }
        }
    }

    /** @param array<string, mixed> $row Authorized membership metadata */
    public function reason(string $parent, array $row): void
    {
        if (!$this->sourceContext) {
            return;
        }
        $key = bin2hex((string) $row['membership_uuid']);
        if (isset($this->reasons[$key])) {
            return;
        }
        $this->reasons[$key] = true;
        $this->append('reason', [
            $parent,
            $key,
            (string) $row['id'],
            (string) $row['membership_position'],
            null === $row['offset_days'] ? null : (string) $row['offset_days'],
            null === $row['offset_seconds'] ? null : (string) $row['offset_seconds'],
        ]);
    }

    public function unit(SeriesSnapshot $snapshot): void
    {
        if (!$this->sourceContext) {
            return;
        }
        $this->append('series', [
            (string) $snapshot->rule->content,
            (string) $snapshot->rule->series,
            bin2hex($snapshot->fingerprint),
            bin2hex($snapshot->sourceGuard),
        ]);
    }

    /** @return list<string> Distinct display publisher keys, bounded by discovery */
    public function publishers(): array
    {
        return array_values($this->publishers);
    }

    /** Preserve the freshly admitted actor/root prefix before complete source validation. */
    public function beginPreparation(): void
    {
        $this->authority();
        if ($this->preparationUsed) {
            throw new LogicException('reader.preparation_state');
        }
        $this->preparationPrefix = hash_copy($this->hash);
        $this->preparationUsed = true;
    }

    public function authority(): ?AccountAuthority
    {
        if (!$this->bound) {
            throw new LogicException('reader.context_not_bound');
        }

        return $this->account;
    }

    /** Complete the operation's source digest from admitted metadata and authority facts. */
    public function finishPreparation(): string
    {
        if (null === $this->preparationPrefix) {
            throw new LogicException('reader.preparation_state');
        }
        $digest = hash_final(hash_copy($this->hash), true);
        $this->hash = $this->preparationPrefix;
        $this->appendDigest(self::PREPARATION_CONTEXT, $digest);
        $this->preparationPrefix = null;

        return $digest;
    }

    /** Fixed-width native guard; a zero marker cannot occur in a JSON record above. */
    public function appendDigest(string $kind, string $digest): void
    {
        if (32 !== \strlen($digest) || \strlen($kind) > 64) {
            throw new LogicException('reader.invalid_context_guard');
        }
        if (!$this->sourceContext) {
            return;
        }
        $encoded = "\0" . pack('N', \strlen($kind)) . $kind . $digest;
        hash_update($this->hash, $encoded);
    }

    /** A resuming caller must prove freshness and current policy; stored context grants no authority. */
    public function resumePreparation(string $digest): void
    {
        $this->authority();
        if ($this->preparationUsed) {
            throw new LogicException('reader.preparation_state');
        }
        $this->appendDigest(self::PREPARATION_CONTEXT, $digest);
        $this->preparationUsed = true;
    }

    public function digest(): string
    {
        if (null !== $this->preparationPrefix) {
            throw new LogicException('reader.preparation_incomplete');
        }

        return hash_final(hash_copy($this->hash));
    }
}
