<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Privacy\Media;

use Calendify\Core\Api\Exception\EnvironmentFailure;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Contract\Media\OriginalPrivacyStorage;
use Calendify\Core\Module\Media\Image\ImageProcessor;
use Calendify\Core\Module\Privacy\Persistence\ErasureOriginalQueries;
use Calendify\Core\Shared\Log\OperationLog;
use Doctrine\DBAL\Connection;
use LogicException;
use Psr\Clock\ClockInterface;
use SensitiveParameter;

/** File effects only under a durable exclusive SQL reservation or restore catalogue fence.
 * SQL rollback after atomic publication leaves a recognizable exact target for retry.
 *
 * @internal
 */
final readonly class ErasureOriginalRewrite
{
    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
        private OriginalPrivacyStorage $storage,
        private ImageProcessor $images,
        private int $maximumBytes,
        private OperationLog $operationLog,
        private ErasureMediaCustody $erasureMediaCustody,
        private ErasureOriginalQueries $erasureOriginalQueries,
    ) {}

    /** @param array<string,mixed> $work */
    public function execute(array $work): void
    {
        $this->transaction();
        $id = Identity::fromBytes((string) $work['public_uuid']);
        if ('privacy' !== $work['state'] || !(bool) $work['privacy_required'] || null !== $work['uploaded_by']
            || !hash_equals((string) $work['expected_sha256'], (string) $work['sha256'])
            || !$this->erasureMediaCustody->hasSurvivor(
                $id,
                (string) $work['asset_id'],
                null === $work['publisher_id'] ? null : (string) $work['publisher_id'],
                null,
            )) {
            throw new OperationFailed('erasure.original_reservation_conflict');
        }
        $current = $this->read((string) $work['storage_key']);
        $digest = hash('sha256', $current, true);
        if (hash_equals((string) $work['replacement_sha256'], $digest)) {
            $target = $current;
        } elseif (hash_equals((string) $work['expected_sha256'], $digest)) {
            $target = $this->target(
                $current,
                (string) $work['replacement_sha256'],
                (string) $work['target_mime'],
                (int) $work['target_width'],
                (int) $work['target_height'],
                (int) $work['target_size'],
            );
        } else {
            throw new EnvironmentFailure('media.original_integrity_failed');
        }
        $this->storage->replaceReserved(
            (string) $work['storage_key'],
            (string) $work['expected_sha256'],
            (string) $work['replacement_sha256'],
            $target,
        );
        $version = $this->erasureOriginalQueries->promote($work);
        $this->operationLog->record(
            'media.privacy_completed',
            'success',
            $this->clock->now(),
            resource: $id,
            resourceVersion: $version,
        );
    }

    private function transaction(): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('erasure.transaction_required');
        }
    }

    private function read(string $key): string
    {
        $bytes = $this->storage->read($key, $this->maximumBytes);

        return $bytes;
    }

    private function target(
        #[SensitiveParameter] string $current,
        string $digest,
        string $mime,
        int $width,
        int $height,
        int $size,
    ): string {
        $target = $this->images->privacyOriginal($current);
        if (!hash_equals($digest, hash('sha256', $target->content(), true))
            || [$mime, $width, $height, $size] !== [
                $target->mime,
                $target->width,
                $target->height,
                \strlen($target->content()),
            ]) {
            throw new EnvironmentFailure('media.original_integrity_failed');
        }

        return $target->content();
    }
}
