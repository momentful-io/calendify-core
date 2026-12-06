<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Privacy\Media;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Media\Configuration\MediaPolicy;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Contract\IdentityAccess\AccountStateCleanup;
use Calendify\Core\Integration\Contract\Media\OriginalPrivacyStorage;
use Calendify\Core\Module\Media\Image\ImageProcessor;
use Calendify\Core\Module\Privacy\Persistence\ErasureMediaQueries;
use Calendify\Core\Module\Privacy\Persistence\ErasureOriginalQueries;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Log\OperationLog;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/** Installed original-store participant. Reservations are application-owned SQL; physical batches
 * use the configured image/storage policy and explicit durable cleanup work.
 * These explicit transaction/port/image dependencies describe one installed lifecycle.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class ErasureOriginalCleanup implements AccountStateCleanup
{
    public function __construct(
        private ErasureMediaFileDeletion $erasureMediaFileDeletion,
        private Connection $connection,
        private ClockInterface $clock,
        private OriginalPrivacyStorage $storage,
        private ImageProcessor $images,
        private MediaPolicy $policy,
        private InstallationGuard $installationGuard,
        private ErasureOriginalQueries $erasureOriginalQueries,
        private TransactionManager $transactionManager,
        private ErasureMediaQueries $erasureMediaQueries,
        private OperationLog $operationLog,
        private ErasureMediaCustody $erasureMediaCustody,
    ) {}

    public function key(): string
    {
        return 'calendify.media.originals.1';
    }

    /** @param list<Identity> $deleting Current validated sole-media deletion choices */
    public function reserve(Identity $subject, string $account, array $deleting = []): void
    {
        $preview = new ErasureOriginalPreview($this->storage, $this->images, $this->policy);
        (new ErasureOriginalReservation(
            connection: $this->connection,
            clock: $this->clock,
            preview: $preview,
            operationLog: $this->operationLog,
            erasureOriginalQueries: $this->erasureOriginalQueries,
            erasureMediaCustody: $this->erasureMediaCustody,
        ))->reserve($subject, $account, $deleting);
    }

    /** Only the confirmed erasure coordinator may reserve affected originals. */

    public function erase(Identity $account, int $limit): bool
    {
        return $this->batch($account, $limit);
    }

    private function batch(Identity $identity, int $limit): bool
    {
        if ($limit < 1 || $limit > 1000) {
            throw new InvalidInput('erasure.invalid_cleanup_limit');
        }
        $this->assertReady();
        $queries = $this->erasureOriginalQueries;
        $rewrite = new ErasureOriginalRewrite(
            connection: $this->connection,
            clock: $this->clock,
            storage: $this->storage,
            images: $this->images,
            maximumBytes: $this->policy->maxOriginalBytes,
            operationLog: $this->operationLog,
            erasureMediaCustody: $this->erasureMediaCustody,
            erasureOriginalQueries: $this->erasureOriginalQueries,
        );
        for ($index = 0; $index < $limit; ++$index) {
            $empty = $this->one($identity, $queries, $rewrite);
            if ($empty) {
                return true;
            }
        }

        return $this->transactionManager->runOnce(fn(): bool
            => false === $queries->nextWork($identity)
            && !$this->erasureMediaQueries->hasWork($identity));
    }

    public function assertReady(): void
    {
        $this->installationGuard->checkStorage();
    }

    private function one(Identity $identity, ErasureOriginalQueries $queries, ErasureOriginalRewrite $rewrite): bool
    {
        return $this->transactionManager->runOnce(function () use ($identity, $queries, $rewrite): bool {
            $row = $queries->nextWork($identity);
            if ($this->erasureMediaFileDeletion->one($identity)) {
                return false;
            }
            if (false === $row) {
                return true;
            }
            $rewrite->execute($row);

            return false;
        });
    }
}
