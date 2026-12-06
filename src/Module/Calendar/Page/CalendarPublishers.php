<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Page;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Dto\Publisher as PublisherView;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Access\PublisherAccess;
use Calendify\Core\Module\Accounts\Persistence\PublisherQueries;
use Calendify\Core\Module\Calendar\Source\CalendarReadContext;

/** Per-read publisher policy context; names are hydrated only for the accepted page.
 * @internal
 */
final class CalendarPublishers
{
    /** @var array<string, array<string, mixed>> */
    private array $readable = [];

    public function __construct(
        private readonly RoleGrants $roleGrants,
        private readonly PublisherAccess $publisherAccess,
        private readonly PublisherQueries $publisherQueries,
    ) {}

    public function prepare(CalendarReadContext $context): void
    {
        $this->load($context->publishers(), $context->authority(), $context);
    }

    /** @param list<string> $keys */
    private function load(array $keys, ?AccountAuthority $account, ?CalendarReadContext $context = null): void
    {
        $scopes = null === $account ? [] : ($this->roleGrants)->scopes($account->id, CoreAction::PublisherReadPrivate->value);
        $access = $this->publisherAccess;
        usort($keys, static function (string $left, string $right): int {
            return (\strlen($left) <=> \strlen($right)) ?: strcmp($left, $right);
        });
        foreach (array_chunk($keys, 500) as $batch) {
            $rows = $this->publisherQueries->pagePublishers($batch);
            if (\count($rows) !== \count($batch)) {
                throw new OperationFailed(
                    'evaluation.context_changed',
                    failureKind: FailureKind::Incomplete,
                    failureCode: 'evaluation.incomplete',
                );
            }
            foreach ($rows as $row) {
                $id = (string) $row['id'];
                if (!$access->readable($row, $account, $scopes)) {
                    // A private publisher's name/version cannot affect an unauthorized cursor.
                    $context?->append('publisher', [$id, false]);
                    continue;
                }
                $this->readable['p' . $id] = $row;
                $context?->append(
                    'publisher',
                    [
                        $id,
                        true,
                        bin2hex((string) $row['public_uuid']),
                        (string) $row['visibility'],
                        (string) $row['version'],
                    ],
                );
            }
        }
    }

    /** Current independent publisher admission for an already admitted identity page.
     * @param list<array<string,mixed>> $publications
     */
    public function preparePage(array $publications, ?AccountAuthority $account): void
    {
        $keys = array_values(
            array_unique(array_map(static fn(array $row): string => (string) $row['publisher_id'], $publications)),
        );
        $this->load($keys, $account);
    }

    /**
     * @param list<array<string, mixed>> $publications Authorized page metadata, including root
     *
     * @return array<string, PublisherView> Keyed by internal publisher key, never exposed as an ID
     */
    public function views(array $publications): array
    {
        $wanted = [];
        foreach ($publications as $row) {
            $key = 'p' . $row['publisher_id'];
            if (isset($this->readable[$key])) {
                $wanted[$key] = $this->readable[$key];
            }
        }
        if ([] === $wanted) {
            return [];
        }
        $result = [];
        foreach (($this->publisherQueries)->publisherNames($wanted) as $row) {
            $metadata = $this->readable['p' . $row['id']];
            $result['p' . $row['id']] = new PublisherView(
                Identity::fromBytes((string) $metadata['public_uuid']), (string) $row['name'],
                (string) $metadata['visibility'], (string) $metadata['version'],
            );
        }

        return $result;
    }
}
