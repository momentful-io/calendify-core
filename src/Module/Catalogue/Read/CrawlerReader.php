<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Catalogue\Read;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Publishing\CrawlerReaderInterface;
use Calendify\Core\Api\Publishing\Dto\CrawlItem;
use Calendify\Core\Api\Publishing\Dto\CrawlPartition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Persistence\AccountStore;
use Calendify\Core\Module\Accounts\Profile\AccountProfiles;
use Calendify\Core\Module\Publishing\Persistence\PublicationQueries;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Access\OperationAvailability;
use Calendify\Core\Shared\Extension\TypeRegistry;
use DateTimeImmutable;
use DateTimeZone;
use Generator;

/** Batch scalar metadata, then use existing anonymous read policy before emitting any inventory.
 * DTOs, existing authorization, SQL and transaction collaborators stay at this read boundary.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class CrawlerReader implements CrawlerReaderInterface
{
    public function __construct(
        private TypeRegistry $types,
        private TransactionManager $transactionManager,
        private PublicationQueries $publicationQueries,
        private PublicationAccess $publicationAccess,
        private AccountStore $accountStore,
        private AccountProfiles $accountProfiles,
        private OperationAvailability $operationAvailability,
        private bool $mainConsistency = true,
    ) {}

    public function partitions(array $types, int $limit = 5000, bool $accounts = true): array
    {
        $this->limit($limit);
        $types = $this->typeKeys($types);
        $this->operationAvailability->require('catalogue.read');

        return $this->transactionManager->read(function () use ($types, $limit, $accounts): array {
            $buckets = $partitions = [];
            foreach ($this->items($types, $accounts, null, null) as $item) {
                $key = $item->kind . '|' . $item->type . '|' . $item->date;
                [$count, $after] = $buckets[$key] ?? [0, null];
                if (0 === $count % $limit) {
                    $partitions[] = new CrawlPartition($item->kind, $item->type, $item->date, $after);
                }
                $buckets[$key] = [$count + 1, $item->id];
            }

            return $partitions;
        });
    }

    private function limit(int $limit): void
    {
        if ($limit < 1 || $limit > 5000) {
            throw new InvalidInput('crawler.invalid_limit');
        }
    }

    /** @param array<array-key,mixed> $types
     * @return list<string>
     */
    private function typeKeys(array $types): array
    {
        if (!array_is_list($types) || \count($types) > 64) {
            throw new InvalidInput('crawler.invalid_selection');
        }
        $keys = [];
        foreach ($types as $type) {
            if (!\is_string($type)) {
                throw new InvalidInput('crawler.invalid_selection');
            }
            $this->types->definition($type);
            $keys[$type] = $type;
        }

        return array_values($keys);
    }

    public function read(
        string $kind,
        string $date,
        ?string $type = null,
        ?Identity $after = null,
        int $limit = 5000,
    ): array {
        $this->limit($limit);
        $window = $this->date($date);
        if ('user' === $kind ? null !== $type : (null === $type || $this->types->definition($type)->kind->value !== $kind)) {
            throw new InvalidInput('crawler.invalid_selection');
        }
        $this->operationAvailability->require('catalogue.read');

        return $this->transactionManager->read(function () use ($kind, $window, $type, $after, $limit): array {
            $result = [];
            foreach ($this->items(null === $type ? [] : [$type], 'user' === $kind, $window, $after) as $item) {
                $result[] = $item;
                if (\count($result) === $limit) {
                    break;
                }
            }

            return $result;
        });
    }

    /** @return array{string,string} UTC creation-day boundaries. */
    private function date(string $date): array
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
        if (false === $parsed || $parsed->format('Y-m-d') !== $date || '9999-12-31' === $date) {
            throw new InvalidInput('crawler.invalid_date');
        }

        return [$parsed->format('Y-m-d') . ' 00:00:00', $parsed->modify('+1 day')->format('Y-m-d') . ' 00:00:00'];
    }

    /** @param list<string> $types
     * @param array{string,string}|null $window
     *
     * @return Generator<int,CrawlItem>
     */
    private function items(array $types, bool $accounts, ?array $window, ?Identity $after): Generator
    {
        if ([] !== $types) {
            yield from $this->publications($types, $window, $after);
        }
        if ($accounts) {
            yield from $this->accounts($window, $after);
        }
    }

    /** @param non-empty-list<string> $types
     * @param array{string,string}|null $window
     *
     * @return Generator<int,CrawlItem>
     */
    private function publications(array $types, ?array $window, ?Identity $after): Generator
    {
        $queries = $this->publicationQueries;
        $access = $this->publicationAccess;
        do {
            $keys = $queries->crawlerCandidates($types, $window, $after);
            foreach (
                $access->readableBatch(
                    $queries->readMetadata($keys, $this->mainConsistency, false),
                    null,
                ) as $row
            ) {
                yield new CrawlItem(
                    Identity::fromBytes((string) $row['public_uuid']),
                    (string) $row['kind'],
                    (string) $row['type_key'],
                    substr((string) $row['created_at'], 0, 10),
                );
            }
            $last = end($keys);
            $after = false === $last ? $after : Identity::fromBytes($last);
        } while (500 === \count($keys));
    }

    /** @param array{string,string}|null $window
     * @return Generator<int,CrawlItem>
     */
    private function accounts(?array $window, ?Identity $after): Generator
    {
        $queries = $this->accountStore;
        $profiles = $this->accountProfiles;
        do {
            $rows = $queries->crawlerMetadata($window, $after);
            foreach ($rows as $row) {
                if ($profiles->visible($row, null, null)) {
                    yield new CrawlItem(
                        Identity::fromBytes((string) $row['public_uuid']),
                        'user',
                        null,
                        substr((string) $row['created_at'], 0, 10),
                    );
                }
            }
            $last = end($rows);
            $after = false === $last ? $after : Identity::fromBytes((string) $last['public_uuid']);
        } while (500 === \count($rows));
    }
}
