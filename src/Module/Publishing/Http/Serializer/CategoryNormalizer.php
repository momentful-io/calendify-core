<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Serializer;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Module\Publishing\Http\Resource\CategoryPageResource;
use Calendify\Core\Module\Publishing\Http\Resource\CategoryResource;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/** Keep the declared language/name dictionary an object even when empty; authorized roots only. */
final class CategoryNormalizer implements NormalizerInterface
{
    /** @return array<string,mixed>
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    public function normalize(mixed $data, ?string $format = null, array $context = []): array
    {
        if ($data instanceof CategoryResource) {
            return $this->category($data);
        }
        if ($data instanceof CategoryPageResource) {
            return [
                'publisher' => $data->publisher,
                'items' => array_map($this->category(...), $data->items),
                'nextAfter' => $data->nextAfter,
                'canManage' => $data->canManage,
            ];
        }
        throw new InvalidInput('api.unexpected_output');
    }

    /** @return array<string,mixed> */
    private function category(CategoryResource $category): array
    {
        $details = $category->details;

        return [
            'id' => $category->id,
            'publisher' => $category->publisher,
            'version' => $category->version,
            'details' => [
                'key' => $details->key,
                'label' => $details->label,
                'labels' => (object) $details->labels,
            ],
        ];
    }

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return 'json' === $format && ($data instanceof CategoryResource || $data instanceof CategoryPageResource);
    }

    /** @return array<class-string,bool>
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    public function getSupportedTypes(?string $format): array
    {
        return 'json' === $format ? [CategoryResource::class => true, CategoryPageResource::class => true] : [];
    }
}
