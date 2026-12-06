<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Http;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Module\Accounts\Http\Security\ApiPrincipal;
use Calendify\Core\Module\Publishing\Http\Resource\CollectionResource;
use Calendify\Core\Module\Publishing\Http\Resource\EntryResource;
use Calendify\Core\Shared\Json\StrictJson;
use LogicException;
use stdClass;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/** Extract transport context. Current permission decisions belong to Core application operations.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class ApiContext
{
    public function __construct(
        private RequestStack $requests,
        private TokenStorageInterface $tokens,
        private bool $enabled,
        private UrlGeneratorInterface $urls,
    ) {}

    public function matches(Request $request): bool
    {
        return $this->enabled && OwnedResources::contains($request->attributes->get('_api_resource_class'));
    }

    /** @return ($required is true ? AuthenticatedAccount : AuthenticatedAccount|null) */
    public function actor(bool $required = false): ?AuthenticatedAccount
    {
        $user = $this->tokens->getToken()?->getUser();
        if ($user instanceof ApiPrincipal) {
            return $user->actor;
        }
        if ($required) {
            throw new HttpException(401, 'authentication.required');
        }

        return null;
    }

    public function publicationLocation(string $id): string
    {
        return $this->urls->generate('calendify_publication_read', ['id' => $id]);
    }

    public function settingsLocation(): string
    {
        return $this->urls->generate('calendify_account_settings', [], UrlGeneratorInterface::ABSOLUTE_PATH);
    }

    public function accountLocation(string $id): string
    {
        return $this->urls->generate('calendify_account_profile', ['id' => $id], UrlGeneratorInterface::ABSOLUTE_PATH);
    }

    public function mediaLocation(string $id): string
    {
        return $this->urls->generate('calendify_media_asset', ['id' => $id], UrlGeneratorInterface::ABSOLUTE_PATH);
    }

    public function authoredLocation(string $id, ?string $resourceClass): string
    {
        $route = match ($resourceClass) {
            EntryResource::class => 'calendify_entry_read',
            CollectionResource::class => 'calendify_collection_read',
            default => 'calendify_publication_read',
        };

        return $this->urls->generate($route, ['id' => $id]);
    }

    public function membershipLocation(string $collection, string $placement): string
    {
        return $this->urls->generate(
            'calendify_membership_replace',
            ['collection' => $collection, 'placement' => $placement],
        );
    }

    public function captchaLocation(string $id): string
    {
        return $this->urls->generate('calendify_captcha_image', ['id' => $id]);
    }

    public function ownershipOfferLocation(string $id): string
    {
        return $this->urls->generate('calendify_ownership_offer_read', ['id' => $id]);
    }

    /** Command endpoints without a readable target refuse entity conditions before effects. */
    public function unconditional(): void
    {
        if ($this->request()->headers->has('If-Match') || $this->request()->headers->has('If-None-Match')) {
            throw new HttpException(400, 'request.unsupported_condition');
        }
    }

    public function request(): Request
    {
        return $this->requests->getCurrentRequest() ?? throw new LogicException('api.no_request');
    }

    public function payload(mixed $transportValue): string
    {
        $request = $this->request();
        $value = 'json' === $request->getContentTypeFormat() ? $request->attributes->get('_calendify_payload')
            : $transportValue;

        return self::payloadObject($value);
    }

    /** Exact embedded JSON object handling, including empty objects and ordered arrays. */
    public static function payloadObject(mixed $value): string
    {
        if (\is_string($value)) {
            $value = (new StrictJson())->decode($value);
        }
        if (!$value instanceof stdClass) {
            throw new InvalidInput('payload.object_required');
        }

        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
