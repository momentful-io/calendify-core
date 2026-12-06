<?php

declare(strict_types=1);

namespace Calendify\Core\Api\PersonalUse\Configuration;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;

/** Trusted view selection, separate from freshness and authorization.
 * Null type/provider sets retain the unrestricted Core reader. A restricted profile
 * must classify every encountered provider explicitly; unknown support never becomes empty success.
 */
final readonly class StreamProfile
{
    /** @var list<string>|null */
    public ?array $contentTypes;
    /** @var list<string>|null */
    public ?array $collectionTypes;
    /** @var array<string,'fixed'|'relative'|'recurrence'|'custom'>|null */
    public ?array $providers;
    /** @var list<string> */
    public array $capabilities;

    /** @param array<mixed>|null $contentTypes
     * @param list<string>|null $collectionTypes Follow/start roots; nested structural paths remain complete
     * @param array<string,'fixed'|'relative'|'recurrence'|'custom'>|null $providers Explicit installed-provider capability declarations
     * @param list<string> $capabilities
     */
    public function __construct(
        public string $name,
        ?array $contentTypes = null,
        ?array $collectionTypes = null,
        ?array $providers = null,
        array $capabilities = ['fixed', 'relative', 'recurrence', 'custom'],
    ) {
        if (!preg_match('/\A[a-z][a-z0-9_.\/-]{0,63}\z/', $name)) {
            throw new InvalidInput('stream.invalid_profile');
        }
        $this->contentTypes = $this->types($contentTypes);
        $this->collectionTypes = $this->types($collectionTypes);
        $this->capabilities = $this->capabilityList($capabilities);
        $this->providers = $this->providerMap($providers);
        if (null === $providers && $this->capabilities !== ['custom', 'fixed', 'recurrence', 'relative']) {
            throw new InvalidInput('stream.provider_classification_required');
        }
    }

    /** @param array<mixed>|null $types
     * @return list<string>|null
     */
    private function types(?array $types): ?array
    {
        if (null === $types) {
            return null;
        }
        if (!array_is_list($types) || \count($types) > 256
            || \count(array_unique($types, \SORT_REGULAR)) !== \count(
                $types,
            )) {
            throw new InvalidInput('stream.invalid_profile');
        }
        $accepted = [];
        foreach ($types as $key) {
            $accepted[] = $this->key($key);
        }
        sort($accepted, \SORT_STRING);

        return $accepted;
    }

    private function key(mixed $key): string
    {
        if (!\is_string($key) || !preg_match('/\A[a-z][a-z0-9_-]*\.[a-z][a-z0-9_.-]{0,79}\z/', $key)
            || \strlen($key) > 96) {
            throw new InvalidInput('stream.invalid_profile');
        }

        return $key;
    }

    /** @param array<mixed> $capabilities
     * @return list<string>
     */
    private function capabilityList(array $capabilities): array
    {
        if (!array_is_list($capabilities) || [] === $capabilities || \count($capabilities) > 4) {
            throw new InvalidInput('stream.invalid_profile');
        }
        $accepted = [];
        foreach ($capabilities as $capability) {
            if (!\is_string($capability) || !\in_array($capability, ['fixed', 'relative', 'recurrence', 'custom'], true)
                || isset($accepted[$capability])) {
                throw new InvalidInput('stream.invalid_profile');
            }
            $accepted[$capability] = true;
        }
        $keys = array_keys($accepted);
        sort($keys, \SORT_STRING);

        return $keys;
    }

    /** @param array<array-key,mixed>|null $providers
     * @return array<string,'fixed'|'relative'|'recurrence'|'custom'>|null
     */
    private function providerMap(?array $providers): ?array
    {
        if (null === $providers) {
            return null;
        }
        if (\count($providers) > 32) {
            throw new InvalidInput('stream.invalid_profile');
        }
        $accepted = [];
        foreach ($providers as $key => $capability) {
            $key = $this->key($key);
            if (!\in_array($capability, ['fixed', 'relative', 'recurrence', 'custom'], true)) {
                throw new InvalidInput('stream.invalid_profile');
            }
            $accepted[$key] = $capability;
        }
        if (isset($accepted[FixedRuleProvider::KEY]) && 'fixed' !== $accepted[FixedRuleProvider::KEY]) {
            throw new InvalidInput('stream.invalid_profile');
        }
        ksort($accepted, \SORT_STRING);

        return $accepted;
    }

    public function content(string $type): bool
    {
        return null === $this->contentTypes || \in_array($type, $this->contentTypes, true);
    }

    public function collection(string $type): bool
    {
        return null === $this->collectionTypes || \in_array($type, $this->collectionTypes, true);
    }

    public function fixed(): bool
    {
        return null === $this->providers
            || (isset($this->providers[FixedRuleProvider::KEY])
                && $this->provider(
                    FixedRuleProvider::KEY,
                ));
    }

    public function provider(string $key): bool
    {
        if (null === $this->providers) {
            return true;
        }
        $capability = $this->providers[$key] ?? throw new OperationFailed('stream.unclassified_provider');

        return \in_array($capability, $this->capabilities, true);
    }

    /** @return array<string,mixed> Stable public operator/cursor description, never an authority decision. */
    public function describe(): array
    {
        return [
            'name' => $this->name,
            'content_types' => $this->contentTypes,
            'root_collection_types' => $this->collectionTypes,
            'provider_capabilities' => $this->providers,
            'included_capabilities' => $this->capabilities,
        ];
    }
}
