<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Discovery;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;

/** Immutable discovery-plugin descriptor declaring its stable key, version and supported fixed selection needs. */
final readonly class DiscoveryDefinition
{
    public function __construct(
        public string $key,
        public string $version = '1',
        public bool $requiresSeed = false,
        public string $contractVersion = '0.1',
        public ?string $personal = null,
    ) {
        if (\strlen($key) > 128 || !preg_match('/\A[a-z][a-z0-9_-]*\.[a-z][a-z0-9_.-]{0,95}\z/', $key)
            || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,63}\z/', $version)) {
            throw new InvalidInput('discovery.invalid_descriptor');
        }
        if ('0.1' !== $contractVersion) {
            throw new OperationFailed('discovery.incompatible_descriptor');
        }
        if (null !== $personal && !\in_array($personal, CatalogueQuery::PERSONAL_SCOPES, true)) {
            throw new InvalidInput('discovery.invalid_descriptor');
        }
    }

    /** @return array{string,string,bool,string,?string} */
    public function context(): array
    {
        return [$this->key, $this->version, $this->requiresSeed, $this->contractVersion, $this->personal];
    }
}
