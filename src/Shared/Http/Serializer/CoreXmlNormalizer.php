<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Http\Serializer;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Media\Dto\MediaText;
use Calendify\Core\Module\Accounts\Http\Resource\AccountPatchInput;
use Calendify\Core\Module\Accounts\Http\Resource\AccountProfileResource;
use Calendify\Core\Module\Accounts\Http\Resource\AccountSettingsResource;
use Calendify\Core\Module\Accounts\Http\Resource\ProfileAddressResource;
use Calendify\Core\Module\Catalogue\Http\Resource\CataloguePageResource;
use Calendify\Core\Module\Catalogue\Http\Resource\DiscoveryPageResource;
use Calendify\Core\Module\Catalogue\Http\Resource\DiscoverySectionsResource;
use Calendify\Core\Module\Importing\Http\Resource\ImportRunResource;
use Calendify\Core\Module\Media\Http\Resource\AvatarInput;
use Calendify\Core\Module\Media\Http\Resource\MediaAssetPageResource;
use Calendify\Core\Module\Media\Http\Resource\MediaAssetResource;
use Calendify\Core\Module\Media\Http\Resource\MediaAttributionInput;
use Calendify\Core\Module\Media\Http\Resource\MediaAttributionResource;
use Calendify\Core\Module\Media\Http\Resource\MediaChoicePageResource;
use Calendify\Core\Module\Media\Http\Resource\MediaPatchInput;
use Calendify\Core\Module\Media\Http\Resource\MediaRemoveUseInput;
use Calendify\Core\Module\Media\Http\Resource\MediaTextInput;
use Calendify\Core\Module\Media\Http\Resource\MediaUploadInput;
use Calendify\Core\Module\Media\Http\Resource\MediaUseInput;
use Calendify\Core\Module\Media\Http\Resource\MediaViewResource;
use Calendify\Core\Module\Media\Http\Resource\MediaViewsResource;
use Calendify\Core\Module\Personal\Http\Resource\FeedCredentialInput;
use Calendify\Core\Module\Personal\Http\Resource\FeedCredentialPageResource;
use Calendify\Core\Module\Personal\Http\Resource\FeedCredentialResource;
use Calendify\Core\Module\Personal\Http\Resource\ForegroundNotificationInput;
use Calendify\Core\Module\Personal\Http\Resource\ForegroundNotificationResource;
use Calendify\Core\Module\Publishing\Http\Resource\CategoriesInput;
use Calendify\Core\Module\Publishing\Http\Resource\CategoryInput;
use Calendify\Core\Module\Publishing\Http\Resource\CategoryPageResource;
use Calendify\Core\Module\Publishing\Http\Resource\CategoryResource;
use Calendify\Core\Module\Publishing\Http\Resource\CollectionPatchInput;
use Calendify\Core\Module\Publishing\Http\Resource\ContextCollectionsResource;
use Calendify\Core\Module\Publishing\Http\Resource\CreatePublicationInput;
use Calendify\Core\Module\Publishing\Http\Resource\DeletionPreviewResource;
use Calendify\Core\Module\Publishing\Http\Resource\DeletionResultResource;
use Calendify\Core\Module\Publishing\Http\Resource\EntryPatchInput;
use Calendify\Core\Module\Publishing\Http\Resource\EventRelationChoicesResource;
use Calendify\Core\Module\Publishing\Http\Resource\LocationBulkInput;
use Calendify\Core\Module\Publishing\Http\Resource\LocationInput;
use Calendify\Core\Module\Publishing\Http\Resource\MainCollectionChoicesResource;
use Calendify\Core\Module\Publishing\Http\Resource\PeopleInput;
use Calendify\Core\Module\Publishing\Http\Resource\PersonBulkInput;
use Calendify\Core\Module\Publishing\Http\Resource\PersonInput;
use Calendify\Core\Module\Publishing\Http\Resource\PersonPageResource;
use Calendify\Core\Module\Publishing\Http\Resource\PersonProfileResource;
use Calendify\Core\Module\Publishing\Http\Resource\PersonResource;
use Calendify\Core\Module\Publishing\Http\Resource\PublicationContextResource;
use Calendify\Core\Module\Publishing\Http\Resource\PublicationDeletionInput;
use Calendify\Core\Module\Publishing\Http\Resource\RelatedEntriesResource;
use Calendify\Core\Module\Publishing\Http\Resource\RoomInput;
use Symfony\Component\Serializer\Normalizer\DenormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/** Closed authored-resource XML preserves null versus empty and every admitted UTF-8 string.
 * Only explicitly declared resource/input shapes enter this codec; account authentication stays separate.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final class CoreXmlNormalizer implements NormalizerInterface, DenormalizerInterface, DenormalizerAwareInterface
{
    use DenormalizerAwareTrait;

    private const OUTPUT = [
        AccountSettingsResource::class,
        ProfileAddressResource::class,
        AccountProfileResource::class,
        MediaAttributionResource::class,
        MediaAssetResource::class,
        MediaAssetPageResource::class,
        MediaChoicePageResource::class,
        MediaViewsResource::class,
        MediaViewResource::class,
        MediaText::class,
        PersonResource::class,
        PersonPageResource::class,
        PersonProfileResource::class,
        CategoryResource::class,
        CategoryPageResource::class,
        DeletionPreviewResource::class,
        DeletionResultResource::class,
        MainCollectionChoicesResource::class,
        PublicationContextResource::class,
        ContextCollectionsResource::class,
        EventRelationChoicesResource::class,
        RelatedEntriesResource::class,
        CataloguePageResource::class,
        DiscoverySectionsResource::class,
        DiscoveryPageResource::class,
        FeedCredentialResource::class,
        FeedCredentialPageResource::class,
        ForegroundNotificationResource::class,
        ImportRunResource::class,
    ];
    private const INPUT = [
        MediaAttributionInput::class,
        MediaUploadInput::class,
        MediaTextInput::class,
        MediaUseInput::class,
        MediaRemoveUseInput::class,
        AvatarInput::class,
        PersonInput::class,
        PeopleInput::class,
        CategoryInput::class,
        CategoriesInput::class,
        CreatePublicationInput::class,
        PublicationDeletionInput::class,
        RoomInput::class,
        FeedCredentialInput::class,
        ForegroundNotificationInput::class,
        PersonBulkInput::class,
        LocationBulkInput::class,
        EntryPatchInput::class,
        CollectionPatchInput::class,
        AccountPatchInput::class,
        MediaPatchInput::class,
    ];
    private const XSI_NAMESPACE = 'http://www.w3.org/2001/XMLSchema-instance';

    /** @return array<string,mixed>
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    public function normalize(mixed $data, ?string $format = null, array $context = []): array
    {
        if (!is_object($data) || !in_array($data::class, self::OUTPUT, true)) {
            throw new InvalidInput('api.unexpected_output');
        }
        $result = ['@xmlns:xsi' => self::XSI_NAMESPACE];
        foreach (get_object_vars($data) as $key => $value) {
            $result[$key] = $this->encode($value);
        }

        return $result;
    }

    private function encode(mixed $value): mixed
    {
        if (null === $value) {
            return ['@xsi:nil' => 'true'];
        }
        if (is_string($value)
            && (str_contains($value, "\r")
                || preg_match(
                    '/[^\x09\x0A\x0D\x20-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u',
                    $value,
                ))) {
            return ['@encoding' => 'base64', '#' => base64_encode($value)];
        }
        if (is_object($value)) {
            $value = get_object_vars($value);
        }

        return is_array($value) ? array_map($this->encode(...), $value) : $value;
    }

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return 'xml' === $format && is_object($data) && in_array($data::class, self::OUTPUT, true);
    }

    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): mixed
    {
        $decoded = $this->decode($data);
        if (!is_array($decoded)) {
            throw new InvalidInput('request.object_required');
        }

        return $this->denormalizer->denormalize(
            $this->input($decoded, $type),
            $type,
            $format,
            ['calendify_authored_xml_decoded' => true] + $context,
        );
    }

    private function decode(mixed $value, int $depth = 0): mixed
    {
        if ($depth > 16) {
            throw new InvalidInput('request.invalid');
        }
        if (!is_array($value)) {
            return $value;
        }
        if (array_key_exists('@xsi:nil', $value)) {
            if ([] !== array_diff(array_keys($value), ['@xsi:nil', '#'])
                || !in_array(
                    $value['@xsi:nil'],
                    ['true', '1', 1],
                    true,
                )
                || '' !== ($value['#'] ?? '')) {
                throw new InvalidInput('request.invalid');
            }

            return null;
        }
        if (array_key_exists('@encoding', $value)) {
            return $this->decodeText($value);
        }
        $result = [];
        foreach ($value as $key => $child) {
            $result[$key] = $this->decode($child, $depth + 1);
        }

        return $result;
    }

    /** @param array<array-key,mixed> $value */
    private function decodeText(array $value): string
    {
        if ('base64' !== $value['@encoding'] || [] !== array_diff(array_keys($value), ['@encoding', '#'])
            || !is_string(
                $value['#'] ?? null,
            )) {
            throw new InvalidInput('request.invalid');
        }
        $text = base64_decode($value['#'], true);
        if (false === $text || base64_encode($text) !== $value['#'] || !mb_check_encoding($text, 'UTF-8')) {
            throw new InvalidInput('request.invalid');
        }

        return $text;
    }

    /** @param array<array-key,mixed> $decoded
     * @return array<array-key,mixed>
     */
    private function input(array $decoded, string $type): array
    {
        if (isset($decoded['@xmlns:xsi'])) {
            if (self::XSI_NAMESPACE !== $decoded['@xmlns:xsi']) {
                throw new InvalidInput('request.invalid');
            }
            unset($decoded['@xmlns:xsi']);
        }

        if (FeedCredentialInput::class === $type && array_key_exists('favoritesOnly', $decoded)) {
            $decoded['favoritesOnly'] = $this->boolean($decoded['favoritesOnly']);
        }
        if (ForegroundNotificationInput::class === $type && array_key_exists('known', $decoded)) {
            $decoded['known'] = $this->categoryList($decoded['known']);
        }

        return $this->fieldLists($this->catalogueItems($decoded, $type), $type);
    }

    private function boolean(mixed $value): bool
    {
        if (\in_array($value, [true, 'true', 1, '1'], true)) {
            return true;
        }
        if (\in_array($value, [false, 'false', 0, '0'], true)) {
            return false;
        }
        throw new InvalidInput('request.invalid');
    }

    private function categoryList(mixed $entries): mixed
    {
        if (!\is_string($entries)) {
            return $entries;
        }

        return '' === $entries ? [] : [$entries];
    }

    /** @param array<array-key,mixed> $decoded
     * @return array<array-key,mixed>
     */
    private function fieldLists(array $decoded, string $type): array
    {
        $decoded = $this->localizedLabels($decoded, $type);
        $decoded = $this->attributionConsent($decoded, $type);
        if (PeopleInput::class === $type && array_key_exists('entries', $decoded)) {
            $decoded['entries'] = $this->recordList($decoded['entries'], 'personId');
        }
        if (CategoriesInput::class === $type && array_key_exists('entries', $decoded)) {
            $decoded['entries'] = $this->categoryList($decoded['entries']);
        }
        if (CreatePublicationInput::class === $type) {
            $decoded = $this->creationLists($decoded);
        }
        if (\in_array($type, [EntryPatchInput::class, CollectionPatchInput::class], true)) {
            $decoded = $this->patchLists($decoded, $type);
        }
        if (PublicationDeletionInput::class === $type) {
            $decoded = $this->deletionLists($decoded);
        }

        return $decoded;
    }

    /** @param array<array-key,mixed> $decoded
     * @return array<array-key,mixed>
     */
    private function localizedLabels(array $decoded, string $type): array
    {
        if (\in_array($type, [PersonInput::class, CategoryInput::class], true) && \is_array($decoded['details'] ?? null)
            && '' === ($decoded['details']['labels'] ?? null)) {
            $decoded['details']['labels'] = [];
        }

        return $decoded;
    }

    /** @param array<array-key,mixed> $decoded
     * @return array<array-key,mixed>
     */
    private function attributionConsent(array $decoded, string $type): array
    {
        if (MediaPatchInput::class === $type && is_array($decoded['attribution'] ?? null)) {
            $decoded['attribution'] = $this->attributionConsent($decoded['attribution'], MediaAttributionInput::class);
        }
        if (MediaAttributionInput::class !== $type || !array_key_exists('confirmed', $decoded)) {
            return $decoded;
        }
        $decoded['confirmed'] = $this->boolean($decoded['confirmed']);

        return $decoded;
    }

    private function recordList(mixed $entries, string $identity): mixed
    {
        if ('' === $entries) {
            return [];
        }

        return \is_array($entries) && array_key_exists($identity, $entries) ? [$entries] : $entries;
    }

    /** @param array<array-key,mixed> $decoded
     * @return array<array-key,mixed>
     */
    private function creationLists(array $decoded): array
    {
        foreach (['people' => PeopleInput::class, 'categories' => CategoriesInput::class] as $field => $type) {
            if (\is_array($decoded[$field] ?? null)) {
                $decoded[$field] = $this->input($decoded[$field], $type);
            }
        }

        return $decoded;
    }

    /** @param array<array-key,mixed> $decoded
     * @return array<array-key,mixed>
     */
    private function patchLists(array $decoded, string $type): array
    {
        if (array_key_exists('categories', $decoded)) {
            $decoded['categories'] = $this->categoryList($decoded['categories']);
        }
        if (array_key_exists('people', $decoded)) {
            $decoded['people'] = $this->recordList($decoded['people'], 'personId');
        }
        if (CollectionPatchInput::class === $type && array_key_exists('propagateVisibility', $decoded)) {
            $decoded['propagateVisibility'] = $this->boolean($decoded['propagateVisibility']);
        }
        if (is_array($decoded['relations'] ?? null)) {
            foreach ($decoded['relations'] as &$targets) {
                $targets = $this->categoryList($targets);
            }
            unset($targets);
        }

        return $decoded;
    }

    /** @param array<array-key,mixed> $decoded
     * @return array<array-key,mixed>
     */
    private function deletionLists(array $decoded): array
    {
        if (array_key_exists('targets', $decoded)) {
            $decoded['targets'] = $this->recordList($decoded['targets'], 'id');
        }

        return $decoded;
    }

    /** @param array<array-key,mixed> $decoded
     * @return array<array-key,mixed>
     */
    private function catalogueItems(array $decoded, string $type): array
    {
        if (!\in_array($type, [PersonBulkInput::class, LocationBulkInput::class], true)
            || !array_key_exists(
                'items',
                $decoded,
            )) {
            return $decoded;
        }
        $items = $this->recordList($decoded['items'], 'creationId');
        if (!\is_array($items)) {
            throw new InvalidInput('request.invalid');
        }
        foreach ($items as &$item) {
            if (!\is_array($item)) {
                throw new InvalidInput('request.invalid');
            }
            $item = $this->localizedLabels(
                $item,
                PersonBulkInput::class === $type ? PersonInput::class : LocationInput::class,
            );
        }
        unset($item);
        $decoded['items'] = $items;

        return $decoded;
    }

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function supportsDenormalization(
        mixed $data,
        string $type,
        ?string $format = null,
        array $context = [],
    ): bool {
        return 'xml' === $format && in_array($type, self::INPUT, true)
            && !($context['calendify_authored_xml_decoded'] ?? false);
    }

    /** @return array<class-string,bool> */
    public function getSupportedTypes(?string $format): array
    {
        return 'xml' === $format ? array_fill_keys(self::OUTPUT, true) + array_fill_keys(self::INPUT, false) : [];
    }
}
