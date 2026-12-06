<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Serializer;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Module\Publishing\Http\Resource\PersonDetailsInput;
use Calendify\Core\Module\Publishing\Http\Resource\PersonPageResource;
use Calendify\Core\Module\Publishing\Http\Resource\PersonProfileResource;
use Calendify\Core\Module\Publishing\Http\Resource\PersonResource;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/** Keep the declared language/name dictionary an object even when empty; authorized roots only. */
final class PersonNormalizer implements NormalizerInterface
{
    /** @return array<string,mixed>
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    public function normalize(mixed $data, ?string $format = null, array $context = []): array
    {
        if ($data instanceof PersonResource) {
            return $this->person($data);
        }
        if ($data instanceof PersonProfileResource) {
            return [
                'id' => $data->id,
                'details' => $this->details($data->details),
                'entries' => $data->entries,
                'nextAfter' => $data->nextAfter,
            ];
        }
        if ($data instanceof PersonPageResource) {
            return [
                'publisher' => $data->publisher,
                'items' => array_map($this->person(...), $data->items),
                'nextAfter' => $data->nextAfter,
                'canManage' => $data->canManage,
                'roles' => $data->roles,
            ];
        }
        throw new InvalidInput('api.unexpected_output');
    }

    /** @return array<string,mixed> */
    private function person(PersonResource $person): array
    {
        return [
            'id' => $person->id,
            'publisher' => $person->publisher,
            'version' => $person->version,
            'details' => $this->details($person->details),
        ];
    }

    /** @return array<string,mixed> */
    private function details(PersonDetailsInput $details): array
    {
        return [
            'displayName' => $details->displayName,
            'biography' => $details->biography,
            'website' => $details->website,
            'labels' => (object) $details->labels,
        ];
    }

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return 'json' === $format
            && ($data instanceof PersonResource || $data instanceof PersonPageResource
                || $data instanceof PersonProfileResource);
    }

    /** @return array<class-string,bool>
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    public function getSupportedTypes(?string $format): array
    {
        return 'json' === $format ? [
            PersonResource::class => true,
            PersonPageResource::class => true,
            PersonProfileResource::class => true,
        ] : [];
    }
}
