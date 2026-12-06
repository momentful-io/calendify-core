<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Privacy;

use Calendify\Core\Integration\Contract\Media\OriginalPrivacyStorage;
use RuntimeException;
use SensitiveParameter;

/** Only wraps this test's invented local store; interruption occurs after atomic publication. */
final class OriginalPrivacyStorageProbe implements OriginalPrivacyStorage
{
    public bool $failBeforeReplace = false;
    public bool $failAfterReplace = false;
    public bool $failBeforeRemove = false;
    public bool $failAfterRemove = false;
    public int $removes = 0;

    public function __construct(private readonly OriginalPrivacyStorage $storage) {}

    public function put(string $key, #[SensitiveParameter] string $bytes): void
    {
        $this->storage->put($key, $bytes);
    }

    public function read(string $key, int $maximumBytes): string
    {
        return $this->storage->read($key, $maximumBytes);
    }

    public function remove(string $key): void
    {
        if ($this->failBeforeRemove) {
            $this->failBeforeRemove = false;
            throw new RuntimeException('synthetic.original_remove_unavailable');
        }
        $this->storage->remove($key);
        ++$this->removes;
        if ($this->failAfterRemove) {
            $this->failAfterRemove = false;
            throw new RuntimeException('synthetic.interrupted_after_original_remove');
        }
    }

    public function replaceReserved(
        string $key,
        string $expectedSha256,
        string $replacementSha256,
        #[SensitiveParameter] string $bytes,
    ): void {
        if ($this->failBeforeReplace) {
            $this->failBeforeReplace = false;
            throw new RuntimeException('synthetic.original_replace_unavailable');
        }
        $this->storage->replaceReserved($key, $expectedSha256, $replacementSha256, $bytes);
        if ($this->failAfterReplace) {
            $this->failAfterReplace = false;
            throw new RuntimeException('synthetic.interrupted_after_original_replace');
        }
    }
}
