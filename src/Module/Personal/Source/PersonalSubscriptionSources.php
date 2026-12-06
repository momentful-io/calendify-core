<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Source;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Personal\Persistence\PersonalSourceQueries;
use Calendify\Core\Shared\Time\LocalTimeResolver;

/** One owner-bound keyset for follows and participation, with current state validation and no cached access decision.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class PersonalSubscriptionSources
{
    public function __construct(private PersonalSourceQueries $personalSourceQueries) {}

    /** @return array{list<PersonalSelectionSource>,list<PersonalRunSource>} */
    public function capture(AccountAuthority $owner, ?Identity $run = null): array
    {
        $follows = $runs = $zones = [];
        $after = null;
        do {
            $rows = $this->batch($owner->id, $after, $run);
            foreach ($rows as $row) {
                if ('active' !== $row['state']) {
                    throw new OperationFailed('selection.invalid_participation');
                }
                $collection = Identity::fromBytes((string) $row['collection_uuid']);
                if (null === $row['run_id']) {
                    $follows[] = new PersonalSelectionSource(
                        'follow',
                        (string) $row['collection_key'],
                        null,
                        null,
                        SelectionTarget::publication($collection),
                    );
                    continue;
                }
                $runs[] = $this->programmeRunSource($row, $collection, $zones);
            }
            $last = end($rows);
            $after = false === $last ? null : (string) $last['subscription_key'];
        } while (500 === \count($rows));
        // Physical association ids are not semantic cursor inputs. Preserve the
        // prior canonical source order even after reimport/reinsertion.
        usort($follows, static function (PersonalSelectionSource $left, PersonalSelectionSource $right): int {
            return (\strlen($left->publicationKey) <=> \strlen($right->publicationKey))
                ?: strcmp(
                    $left->publicationKey,
                    $right->publicationKey,
                );
        });
        usort($runs, static function (PersonalRunSource $left, PersonalRunSource $right): int {
            return (\strlen($left->key) <=> \strlen($right->key)) ?: strcmp($left->key, $right->key);
        });

        return [$follows, $runs];
    }

    /** @return list<array<string,mixed>> */
    private function batch(string $account, ?string $after, ?Identity $run): array
    {
        return $this->personalSourceQueries->subscriptionBatch($account, $after, $run);
    }

    /** @param array<string,mixed> $row
     * @param array<string,true> $zones
     */
    private function programmeRunSource(array $row, Identity $collection, array &$zones): PersonalRunSource
    {
        $zone = (string) $row['timezone'];
        if (!isset($zones[$zone])) {
            (new LocalTimeResolver())->timezone($zone);
            $zones[$zone] = true;
        }

        return new PersonalRunSource(
            (string) $row['run_id'], Identity::fromBytes((string) $row['run_uuid']),
            (string) $row['collection_key'], $collection, CivilDate::fromString((string) $row['anchor_date']), $zone,
        );
    }
}
