<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media;

use Calendify\Core\Api\Exception\EnvironmentFailure;
use Calendify\Core\Api\Media\Configuration\MediaPolicy;
use Calendify\Core\Api\Media\Dto\MediaBytes;
use Calendify\Core\Api\Media\Dto\MediaView;
use Calendify\Core\Api\Media\Value\RequiredAttribution;
use Calendify\Core\Api\Media\Value\RightsDeclaration;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Contract\Media\OriginalStorage;
use Calendify\Core\Module\Media\Image\ImageProcessor;
use Calendify\Core\Module\Media\Persistence\MediaQueries;
use Calendify\Core\Module\Media\Persistence\MediaUseQueries;
use DomainException;
use InvalidArgumentException;

/** Called only after current contextual admission; never serves an original by its asset ID.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class MediaPresentation
{
    public function __construct(
        private OriginalStorage $storage,
        private ImageProcessor $images,
        private MediaPolicy $policy,
        private MediaUseQueries $mediaUseQueries,
        private MediaQueries $mediaQueries,
    ) {}

    /** Common metadata-only page projection. All owners must already have current read admission.
     * @param list<array<string,mixed>> $owners At most 101 distinct admitted page/root rows
     *
     * @return array<string,MediaView> Internal publication keys; no original locator or owner data
     */
    public static function covers(
        array $owners,
        string $locale,
        MediaQueries $mediaQueries,
        MediaUseQueries $mediaUseQueries,
    ): array {
        [$selected, $languages] = self::selectCovers(
            owners: $owners,
            locale: $locale,
            mediaUseQueries: $mediaUseQueries,
        );
        $queries = $mediaQueries;
        $assets = $queries->presentationBatch(
            array_values(
                array_unique(
                    array_map(static fn(array $selection): string => (string) $selection['use']['asset_id'], $selected),
                ),
            ),
        );
        $rights = [];
        foreach ($assets as $id => $asset) {
            try {
                $parsed = self::rights(
                    ['rights' => (string) $asset['rights'], 'provenance' => (string) $asset['provenance']],
                );
            } catch (DomainException|InvalidArgumentException) {
                // Page covers are optional; singular media retains its explicit unsupported-payload error.
                continue;
            }
            if (null !== $parsed) {
                $rights[$id] = $parsed;
            }
        }
        $texts = $queries->presentationTexts(
            array_map('strval', array_keys($rights)),
            array_values(array_unique($languages)),
        );
        $views = [];
        foreach ($selected as $id => $selection) {
            $asset = (string) $selection['use']['asset_id'];
            if (isset($rights[$asset])) {
                $defaults = ['alt_text' => null, 'caption' => null, 'credit' => null];
                foreach ($selection['locales'] as $language) {
                    foreach (array_keys($defaults) as $field) {
                        $defaults[$field] ??= $texts[$asset][$language][$field] ?? null;
                    }
                }
                try {
                    $views[(string) $id] = self::describe(
                        $selection['use'],
                        $assets[$asset],
                        $rights[$asset],
                        $defaults,
                    );
                } catch (DomainException|InvalidArgumentException) {
                    // An unsupported optional cover does not hide the otherwise readable publication.
                    // Its payload is preserved; the direct media action still reports its own error.
                    continue;
                }
            }
        }

        return $views;
    }

    /** @param list<array<string,mixed>> $owners
     * @return array{array<array-key,array{use:array<string,mixed>,locales:list<string>}>,list<string>}
     */
    private static function selectCovers(array $owners, string $locale, MediaUseQueries $mediaUseQueries): array
    {
        $byOwner = [];
        foreach ($owners as $row) {
            $byOwner[(string) $row['id']] = $row;
        }
        $uses = [];
        foreach (($mediaUseQueries)->coverRows($owners) as $use) {
            $uses[(string) $use['publication_id']][strtolower((string) $use['locale'])] = $use;
        }
        $selected = [];
        $languages = [];
        foreach ($byOwner as $id => $row) {
            $chain = self::locales($locale, (string) $row['default_locale']);
            $languages = [...$languages, ...$chain];
            foreach ($chain as $candidate) {
                if (isset($uses[$id][$candidate])) {
                    $selected[$id] = ['use' => $uses[$id][$candidate], 'locales' => $chain];
                    break;
                }
            }
        }

        return [$selected, array_values(array_unique($languages))];
    }

    /** @return list<string> Same contextual locale policy for singular and page presentation. */
    public static function locales(string $requested, string $default): array
    {
        $requested = strtolower($requested);
        $default = strtolower($default);

        return array_values(
            array_unique([$requested, explode('-', $requested)[0], $default, explode('-', $default)[0], 'en']),
        );
    }

    /** @param array{rights:string,provenance:string} $payload
     * @return array{RightsDeclaration,?RequiredAttribution}|null
     */
    private static function rights(array $payload): ?array
    {
        $rights = (new MediaPayloads())->rights($payload['rights']);
        try {
            return 'cleared' === $rights->status ? [
                $rights,
                (new MediaPayloads())->requiredAttribution($payload['provenance']),
            ] : null;
        } catch (DomainException|InvalidArgumentException) {
            // Unsupported provenance cannot certify required credits for this image.
            return null;
        }
    }

    /** @param array<string,mixed> $use
     * @param array<string,mixed> $asset
     * @param array{RightsDeclaration,?RequiredAttribution} $rights
     * @param array{alt_text:?string,caption:?string,credit:?string} $defaults
     */
    private static function describe(array $use, array $asset, array $rights, array $defaults): MediaView
    {
        // Validate even metadata-only presentation; unknown stored crop selectors remain untouched.
        (new MediaPayloads())->crop($use['crop_recipe']);

        return new MediaView(
            Identity::fromBytes((string) $use['public_uuid']),
            (string) $use['slot_key'],
            (string) ($use['locale'] ?? 'en'),
            $use['alt_text'] ?? $defaults['alt_text'] ?? '',
            $use['caption'] ?? $defaults['caption'],
            $defaults['credit'],
            $rights[0]->license,
            $rights[0]->rightsHolder,
            (int) $asset['width'],
            (int) $asset['height'],
            $rights[1],
        );
    }

    /** @param array<string,mixed> $use
     * @param list<string> $locales
     */
    public function render(array $use, array $locales, int $maximumSize, bool $square = false): ?MediaBytes
    {
        if (null === $this->view($use, $locales)) {
            return null;
        }
        $blob = $this->mediaQueries->blob((string) $use['asset_id']);
        $original = $this->storage->read((string) $blob['storage_key'], $this->policy->maxOriginalBytes);
        if (!hash_equals((string) $blob['sha256'], hash('sha256', $original, true))) {
            throw new EnvironmentFailure('media.original_integrity_failed');
        }
        $bytes = $this->images->render(
            $original,
            $maximumSize,
            (new MediaPayloads())->crop($use['crop_recipe']),
            $square,
        );
        $header = getimagesizefromstring($bytes);
        if (false === $header) {
            throw new EnvironmentFailure('media.rendition_unavailable');
        }

        return new MediaBytes($bytes, 'image/png', $header[0], $header[1]);
    }

    /** @param array<string,mixed> $use
     * @param list<string> $locales
     * @param array<string,mixed>|null $admittedAsset Already locked/current metadata for the same asset
     */
    public function view(array $use, array $locales, ?array $admittedAsset = null): ?MediaView
    {
        $asset = $admittedAsset ?? $this->mediaUseQueries->asset((string) $use['asset_id']);
        if (false === $asset || 'ready' !== $asset['state']) {
            return null;
        }
        try {
            $payload = $this->mediaQueries->presentationPayload((string) $asset['id']);
        } catch (DomainException|InvalidArgumentException) {
            return null;
        }
        $rights = self::rights($payload);
        if (null === $rights) {
            return null;
        }

        return self::describe($use, $asset, $rights, $this->defaults((string) $asset['id'], $locales));
    }

    /** Null falls through per field; explicit empty strings remain empty.
     * @param list<string> $locales
     *
     * @return array{alt_text:?string,caption:?string,credit:?string}
     */
    private function defaults(string $asset, array $locales): array
    {
        $result = ['alt_text' => null, 'caption' => null, 'credit' => null];
        foreach ($locales as $locale) {
            $text = $this->mediaQueries->textRow($asset, $locale);
            if (false !== $text) {
                foreach (array_keys($result) as $key) {
                    $result[$key] ??= $text[$key];
                }
            }
        }

        return $result;
    }
}
