<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Media\Dto\MediaChoice;
use Calendify\Core\Api\Media\Dto\MediaChoicePage;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Media\Persistence\MediaQueries;
use Calendify\Core\Orchestration\TransactionManager;
use DomainException;

/** Use-only editors can choose originals without reading private management payloads.
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") One of the dependencies is the CoreAction enum.
 */
final readonly class MediaChoices
{
    public function __construct(
        private TransactionManager $transactionManager,
        private MediaAccess $mediaAccess,
        private MediaQueries $mediaQueries,
    ) {}

    public function page(
        AuthenticatedAccount $actor,
        ?Identity $publisher,
        ?Identity $after,
        int $limit,
    ): MediaChoicePage {
        if ($limit < 1 || $limit > 50) {
            throw new InvalidInput('media.invalid_page');
        }

        return $this->transactionManager->read(function () use ($actor, $publisher, $after, $limit): MediaChoicePage {
            $access = $this->mediaAccess;
            $account = $access->account($actor);
            $scope = $access->publisher($actor, $account, $publisher, CoreAction::MediaUse->value);
            $store = $this->mediaQueries;
            $rows = $store->page((string) $account['id'], $scope, $after, $limit);
            $more = count($rows) > $limit;
            $items = [];
            foreach (array_slice($rows, 0, $limit) as $row) {
                $id = Identity::fromBytes((string) $row['public_uuid']);
                $asset = $store->metadata($id)
                    ?: throw new OperationFailed(
                        'evaluation.concurrent_change',
                        failureKind: FailureKind::Incomplete,
                        failureCode: 'evaluation.incomplete',
                    );
                $access->require($actor, $account, $asset, CoreAction::MediaUse->value);
                $items[] = new MediaChoice(
                    $id,
                    (string) $asset['version'],
                    (string) $asset['state'],
                    (string) $asset['mime_type'],
                    (int) $asset['width'],
                    (int) $asset['height'],
                    $this->preview($asset),
                );
            }
            $last = end($items);

            return new MediaChoicePage($items, $more && false !== $last ? $last->id : null);
        });
    }

    /** @param array<string,mixed> $asset */
    private function preview(array $asset): bool
    {
        if ('ready' !== $asset['state']) {
            return false;
        }
        try {
            $payload = $this->mediaQueries->payload((string) $asset['id']);

            return 'cleared' === (new MediaPayloads())->rights((string) $payload['rights'])->status;
        } catch (DomainException) {
            return false;
        }
    }
}
