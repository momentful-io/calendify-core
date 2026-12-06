<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Catalogue\Read;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Configuration\DiscoverySection;
use Calendify\Core\Api\Publishing\DiscoveryReaderInterface;
use Calendify\Core\Api\Publishing\Dto\CataloguePage;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Discovery\BuiltinDiscoveryProvider;
use Calendify\Core\Extension\Contract\Discovery\AuthorizedDiscoveryContext;
use Calendify\Core\Extension\Contract\Discovery\DiscoveryDefinition;
use Calendify\Core\Extension\Contract\Discovery\DiscoveryProvider;
use Calendify\Core\Extension\Contract\Discovery\SectionRequest;
use Closure;

/** Fixed installed selections share current authorization, counting, ranking and paging. The query validates language preferences.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class DiscoveryReader implements DiscoveryReaderInterface
{
    /** @var array<string,DiscoverySection> */
    private array $sections;
    /** @var array<string,array{DiscoveryProvider,DiscoveryDefinition}> */
    private array $providers;

    /** @param iterable<DiscoverySection> $sections
     * @param iterable<DiscoveryProvider>|null $providers
     */
    public function __construct(
        private CatalogueReader $catalogue,
        iterable $sections,
        ?iterable $providers = null,
        private string $defaultLocale = 'en',
    ) {
        new CatalogueQuery(locale: $defaultLocale);
        $configured = [];
        foreach ($sections as $section) {
            if (isset($configured[$section->key]) || count($configured) >= 32) {
                throw new InvalidInput('discovery.invalid_sections');
            }
            $configured[$section->key] = $section;
        }
        $this->sections = $configured;
        $installed = [];
        foreach ($providers ?? BuiltinDiscoveryProvider::defaults() as $provider) {
            $definition = $provider->describe();
            if (isset($installed[$definition->key])) {
                throw new OperationFailed('discovery.duplicate_provider');
            }
            $installed[$definition->key] = [$provider, $definition];
        }
        $this->providers = $installed;
    }

    public function sections(): array
    {
        $this->catalogue->requireDiscovery();

        return array_values(
            array_filter($this->sections, static fn(DiscoverySection $section): bool => $section->enabled),
        );
    }

    /** @param array<array-key,mixed> $exclude */
    public function read(
        ?AuthenticatedAccount $actor,
        string $section,
        string $locale = 'en',
        ?int $pageSize = null,
        ?string $cursor = null,
        ?string $seed = null,
        ?string $language = null,
        ?string $timezone = null,
        array $exclude = [],
        ?int $page = null,
    ): CataloguePage {
        $this->catalogue->requireDiscovery();
        $configured = $this->section($section);
        [$provider, $definition] = $this->provider($configured);
        $query = $configured->query(
            $locale,
            $pageSize,
            $cursor,
            $seed,
            $definition->requiresSeed ? 'random' : 'newest',
            $definition->personal,
            $timezone,
            $page,
        );
        $priority = $this->languagePriority($definition, $language ?? $locale, $query->kind);
        $excluded = $this->exclusions($exclude);
        $scope = [
            'languages' => $priority,
            'startable' => $this->startable($definition, $query),
            'upcoming' => 'calendify.random' === $definition->key,
            'excluded' => $excluded,
        ];
        $request = new SectionRequest(
            $section,
            $query->locale,
            $query->pageSize,
            $query->cursor,
            $query->seed,
            $query->page,
        );
        $binding = hash(
            'sha256',
            json_encode([$configured->fingerprint(), $definition->context(), $request->seed, $scope, $query->timezone],
                JSON_THROW_ON_ERROR),
        );
        $read = fn(string $sort, ?Closure $ranking = null): CataloguePage
            => $this->catalogue
            ->forSection($binding, $ranking, $scope)->read(
                $actor,
                $configured->query($locale, $pageSize, $cursor, $seed, $sort, $definition->personal, $timezone, $page),
            );
        $context = new AuthorizedDiscoveryContext(fn(string $sort) => $read($sort),
            fn(Closure $ranking) => $read('newest', $ranking));
        $result = $provider->read($context, $request);
        if (!$result instanceof CataloguePage || !$context->issued($result)) {
            throw new OperationFailed(
                'discovery.provider_scope_violation',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }

        return $result;
    }

    private function section(string $key): DiscoverySection
    {
        $section = $this->sections[$key] ?? null;
        if (null === $section || !$section->enabled) {
            throw new OperationFailed(
                'discovery.section_unavailable',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
        }

        return $section;
    }

    /** @return array{DiscoveryProvider,DiscoveryDefinition} */
    private function provider(DiscoverySection $section): array
    {
        return $this->providers[$section->providerKey] ?? throw new OperationFailed(
            'discovery.provider_unavailable',
            failureKind: FailureKind::Unavailable,
            failureCode: 'capability.unavailable',
        );
    }

    /** Main language preferences affect only the two verified built-in grouped rankings.
     * @return non-empty-list<string>|null
     */
    private function languagePriority(DiscoveryDefinition $definition, string $language, string $kind): ?array
    {
        new CatalogueQuery(locale: $language);
        if ('collection' !== $kind || !\in_array($definition->key, ['calendify.recent', 'calendify.popular'], true)) {
            return null;
        }

        return array_values(
            array_unique(
                array_map(static fn(string $value): string => strtolower(explode('-', $value)[0]),
                    [$language, $this->defaultLocale]),
            ),
        );
    }

    /** @param array<array-key,mixed> $exclude
     * @return array<string,true> canonical binary-UUID keys; no resource lookup or read grant
     */
    private function exclusions(array $exclude): array
    {
        if (!array_is_list($exclude) || \count($exclude) > 3200) {
            throw new InvalidInput('discovery.invalid_exclusions');
        }
        $keys = [];
        foreach ($exclude as $id) {
            if (!$id instanceof Identity) {
                throw new InvalidInput('discovery.invalid_exclusions');
            }
            $keys[bin2hex($id->bytes())] = true;
        }
        ksort($keys, SORT_STRING);

        return $keys;
    }

    private function startable(DiscoveryDefinition $definition, CatalogueQuery $query): ?bool
    {
        if ('calendify.programmes' === $definition->key) {
            return true;
        }
        if ('collection' !== $query->kind) {
            return null;
        }

        return match ($definition->key) {
            'calendify.recent', 'calendify.popular', 'calendify.random' => null === $query->type ? false : null,
            default => null,
        };
    }

    public function requiresSeed(string $section): bool
    {
        return $this->provider($this->section($section))[1]->requiresSeed;
    }

    public function requiresAccount(string $section): bool
    {
        return null !== $this->provider($this->section($section))[1]->personal;
    }
}
