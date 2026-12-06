<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Media\Dto\MediaText;
use Calendify\Core\Api\Media\MediaApiInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Http\MediaResponse;
use Calendify\Core\Integration\Http\QuerySyntax;
use Calendify\Core\Module\Media\Http\MediaPreconditions;
use Calendify\Core\Module\Media\Http\Resource\MediaAssetPageResource;
use Calendify\Core\Module\Media\Http\Resource\MediaAssetResource;
use Calendify\Core\Module\Media\Http\Resource\MediaAttributionResource;
use Calendify\Core\Module\Media\Http\Resource\MediaChoicePageResource;
use Calendify\Core\Shared\Http\ApiContext;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** @implements ProviderInterface<MediaAssetResource|MediaAssetPageResource|MediaChoicePageResource|MediaText|MediaAttributionResource|Response>
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class MediaAssetProvider implements ProviderInterface
{
    public function __construct(
        private ApiContext $context,
        private MediaPreconditions $state,
        private ?MediaApiInterface $media = null,
    ) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): MediaAssetResource
    |MediaAssetPageResource
    |MediaChoicePageResource
    |MediaText
    |MediaAttributionResource
    |Response
    {
        $media = $this->media ?? throw new HttpException(503, 'capability.unavailable');
        $actor = $this->context->actor(true);
        QuerySyntax::validate(
            $this->context->request(),
            match ($operation->getName()) {
                'calendify_media_assets', 'calendify_media_choices' => ['publisher', 'after', 'limit'],
                'calendify_media_text' => ['locale'],
                default => [],
            },
        );
        $query = $this->context->request()->query->all();
        $this->context->request()->attributes->set('_calendify_media_read', true);
        if (in_array($operation->getName(), ['calendify_media_assets', 'calendify_media_choices'], true)) {
            return $this->page($media, $actor, $query, 'calendify_media_choices' === $operation->getName());
        }
        $id = Identity::fromString((string) ($uriVariables['id'] ?? ''));
        if ('calendify_media_text' === $operation->getName()) {
            return $this->text($media, $actor, $id, $query);
        }
        if ('calendify_media_attribution' === $operation->getName()) {
            $review = $media->attribution($actor, $id);
            $this->state->expose($review->asset);

            return MediaAttributionResource::from($review);
        }
        if ('calendify_media_original' === $operation->getName()) {
            return MediaResponse::from($media->original($actor, $id), true);
        }
        if ('calendify_media_preview' === $operation->getName()) {
            return MediaResponse::from($media->preview($actor, $id));
        }
        $asset = $media->asset($actor, $id);
        $this->state->expose($asset);

        return MediaAssetResource::from($asset);
    }

    /** @param array<string,mixed> $query */
    private function page(
        MediaApiInterface $media,
        AuthenticatedAccount $actor,
        array $query,
        bool $useOnly,
    ): MediaAssetPageResource|MediaChoicePageResource {
        $strings = [];
        foreach ($query as $key => $value) {
            if (!is_string($value)) {
                throw new InvalidInput('request.invalid');
            }
            $strings[$key] = $value;
        }
        $query = $strings;
        $limit = $query['limit'] ?? '25';
        if (!preg_match('/\A[1-9][0-9]?\z/', $limit)) {
            throw new InvalidInput('request.invalid');
        }

        $publisher = isset($query['publisher']) ? Identity::fromString($query['publisher']) : null;
        $after = isset($query['after']) ? Identity::fromString($query['after']) : null;

        return $useOnly ? MediaChoicePageResource::from($media->choices($actor, $publisher, $after, (int) $limit))
            : MediaAssetPageResource::from($media->assets($actor, $publisher, $after, (int) $limit));
    }

    /** @param array<string,mixed> $query */
    private function text(MediaApiInterface $media, AuthenticatedAccount $actor, Identity $id, array $query): MediaText
    {
        if (!is_string($query['locale'] ?? 'en')) {
            throw new InvalidInput('request.invalid');
        }

        return $media->defaultText($actor, $id, $query['locale'] ?? 'en');
    }
}
