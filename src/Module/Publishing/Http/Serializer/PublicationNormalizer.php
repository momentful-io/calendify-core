<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Serializer;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Module\Publishing\Http\Resource\AuthoredResource;
use Calendify\Core\Module\Publishing\Http\Resource\CategoryResource;
use Calendify\Core\Module\Publishing\Http\Resource\ParticipantResource;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/** XML carries opaque JSON as text; JSON retains original object/list/scalar types. */
final class PublicationNormalizer implements NormalizerInterface, NormalizerAwareInterface
{
    use NormalizerAwareTrait;

    /**
     * @param array<string, mixed> $context
     *
     * @return array<string, mixed>
     *
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    public function normalize(mixed $data, ?string $format = null, array $context = []): array
    {
        if (!$data instanceof AuthoredResource) {
            throw new InvalidInput('api.unexpected_output');
        }
        $result = get_object_vars($data);
        if ('xml' === $format) {
            $result['payload'] = json_encode(
                $data->payload,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            );
        }
        $result['people'] = array_map(fn(ParticipantResource $item): array => [
            'person' => $this->normalizer->normalize($item->person, $format, $context),
            'role' => $item->role,
            'position' => $item->position,
        ], $data->people);

        $result['categories'] = array_map(
            fn(CategoryResource $item): mixed => $this->normalizer->normalize($item, $format, $context),
            $data->categories,
        );

        return $result;
    }

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof AuthoredResource;
    }

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function getSupportedTypes(?string $format): array
    {
        return [AuthoredResource::class => true];
    }
}
