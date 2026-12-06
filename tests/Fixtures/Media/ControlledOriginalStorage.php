<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Media;

use Calendify\Core\Integration\Contract\Media\OriginalStorage;
use Closure;
use RuntimeException;
use SensitiveParameter;

/** Real storage with exact synthetic fault points and read observation. */
final class ControlledOriginalStorage implements OriginalStorage
{
    public bool $interruptNextPut = false;
    public bool $interruptPartialPut = false;
    public bool $interruptNextRemove = false;
    public int $reads = 0;
    public int $removals = 0;
    /** @var (Closure():void)|null */
    public ?Closure $onPut = null;
    /** @var (Closure():void)|null */
    public ?Closure $onRead = null;

    public function __construct(private readonly OriginalStorage $storage) {}

    public function put(string $key, #[SensitiveParameter] string $bytes): void
    {
        if (null !== $this->onPut) {
            ($this->onPut)();
        }
        if ($this->interruptPartialPut) {
            $this->interruptPartialPut = false;
            $this->storage->put($key, substr($bytes, 0, max(1, intdiv(strlen($bytes), 2))));
            throw new RuntimeException('synthetic.partial_object_interruption');
        }
        $this->storage->put($key, $bytes);
        if ($this->interruptNextPut) {
            $this->interruptNextPut = false;
            throw new RuntimeException('synthetic.interrupted_after_object_write');
        }
    }

    public function read(string $key, int $maximumBytes): string
    {
        ++$this->reads;

        $bytes = $this->storage->read($key, $maximumBytes);
        if (null !== $this->onRead) {
            ($this->onRead)();
        }

        return $bytes;
    }

    public function remove(string $key): void
    {
        ++$this->removals;
        if ($this->interruptNextRemove) {
            $this->interruptNextRemove = false;
            throw new RuntimeException('synthetic.interrupted_object_remove');
        }
        $this->storage->remove($key);
    }
}
