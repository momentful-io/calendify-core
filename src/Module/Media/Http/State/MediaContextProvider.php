<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Media\MediaApiInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Http\MediaResponse;
use Calendify\Core\Integration\Http\QuerySyntax;
use Calendify\Core\Module\Media\Http\Resource\MediaViewResource;
use Calendify\Core\Module\Media\Http\Resource\MediaViewsResource;
use Calendify\Core\Module\Publishing\Http\Resource\CollectionResource;
use Calendify\Core\Module\Publishing\Http\Resource\EntryResource;
use Calendify\Core\Shared\Http\ApiContext;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** @implements ProviderInterface<MediaViewsResource|Response>
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class MediaContextProvider implements ProviderInterface
{
    public function __construct(private ApiContext $context, private ?MediaApiInterface $media = null) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): MediaViewsResource
    |Response
    {
        $media = $this->media ?? throw new HttpException(503, 'capability.unavailable');
        $request = $this->context->request();
        $query = $this->query();
        $locale = $query['locale'] ?? 'en';
        $size = $query['size'] ?? '1024';
        $id = Identity::fromString((string) ($uriVariables['id'] ?? ''));
        $actor = $this->context->actor();
        $request->attributes->set('_calendify_media_read', true);
        $name = $operation->getName();
        $resource = match ($operation->getClass()) {
            EntryResource::class => 'entry',
            CollectionResource::class => 'collection',
            default => null,
        };
        if (\in_array($name, ['calendify_entry_media_image', 'calendify_collection_media_image'], true)) {
            if (!preg_match('/\A[1-9][0-9]{0,3}\z/', $size)) {
                throw new InvalidInput('request.invalid');
            }

            return MediaResponse::from(
                $media->rendition($actor, $id, (string) ($uriVariables['slot'] ?? ''), $locale, (int) $size, $resource),
            );
        }
        if (isset($query['size'])) {
            throw new InvalidInput('request.invalid');
        }

        return match ($name) {
            'calendify_media_avatar' => MediaResponse::from($media->avatar($actor, $id, $locale)),
            default => $this->views($media, $actor, $id, $locale, $name, $resource),
        };
    }

    /** @return array<string,string> */
    private function query(): array
    {
        QuerySyntax::validate($this->context->request(), ['locale', 'size']);
        $query = $this->context->request()->query->all();
        if ([] !== array_diff(array_keys($query), ['locale', 'size'])) {
            throw new InvalidInput('request.invalid');
        }
        $result = [];
        foreach ($query as $key => $value) {
            if (!is_string($value)) {
                throw new InvalidInput('request.invalid');
            }
            $result[$key] = $value;
        }

        return $result;
    }

    private function views(
        MediaApiInterface $media,
        ?AuthenticatedAccount $actor,
        Identity $id,
        string $locale,
        ?string $name,
        ?string $resource,
    ): MediaViewsResource {
        if ('calendify_media_avatar_view' === $name) {
            $view = $media->avatarView($actor, $id, $locale);
            if (null === $view) {
                throw new HttpException(404, 'resource.not_found');
            }

            return new MediaViewsResource((string) $id, [MediaViewResource::from($view)]);
        }
        $views = $media->publication($actor, $id, $locale, $resource);
        if (null === $views) {
            throw new HttpException(404, 'resource.not_found');
        }

        return new MediaViewsResource((string) $id, array_map(MediaViewResource::from(...), $views));
    }
}
