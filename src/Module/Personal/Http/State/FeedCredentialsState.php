<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Http\State;

use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\PersonalUse\PrivateFeedsInterface;
use Calendify\Core\Api\PersonalUse\Value\FeedScope;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Http\QuerySyntax;
use Calendify\Core\Module\Personal\Http\Resource\FeedCredentialInput;
use Calendify\Core\Module\Personal\Http\Resource\FeedCredentialPageResource;
use Calendify\Core\Module\Personal\Http\Resource\FeedCredentialResource;
use Calendify\Core\Shared\Http\ApiContext;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Authenticated owner management of feed credentials; a feed secret cannot select this actor.
 *
 * @implements ProviderInterface<FeedCredentialPageResource>
 * @implements ProcessorInterface<mixed,FeedCredentialResource|Response>
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class FeedCredentialsState implements ProviderInterface, ProcessorInterface
{
    public function __construct(private ApiContext $context, private ?PrivateFeedsInterface $feeds = null) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): FeedCredentialPageResource {
        $this->context->unconditional();
        $request = $this->context->request();
        $request->attributes->set('_calendify_private_read', true);
        QuerySyntax::validate($request, ['after', 'limit', 'locale']);
        $limit = $request->query->get('limit', '25');
        if (!preg_match('/\A(?:[1-9][0-9]?|100)\z/', $limit)) {
            throw new InvalidInput('feed.invalid_page');
        }
        $after = $request->query->get('after');

        return FeedCredentialPageResource::from(
            $this
                ->service()->page(
                    $this->context->actor(true),
                    null === $after ? null : Identity::fromString((string) $after),
                    (int) $limit,
                    (string) $request->query->get('locale', 'en'),
                ),
        );
    }

    private function service(): PrivateFeedsInterface
    {
        return $this->feeds ?? throw new HttpException(503, 'capability.unavailable');
    }

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function process(
        mixed $data,
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): FeedCredentialResource|Response {
        $this->context->unconditional();
        $request = $this->context->request();
        if ([] !== $request->query->all() || '' !== $request->server->get('QUERY_STRING', '')) {
            throw new InvalidInput('request.invalid');
        }
        $actor = $this->context->actor(true);
        if ($operation instanceof Delete) {
            $this->emptyBody();
            $this->service()->revoke($actor, Identity::fromString((string) ($uriVariables['id'] ?? '')));

            return new Response(status: 204);
        }
        if ('calendify_feed_rotate' === $operation->getName()) {
            $this->emptyBody();
            $issued = $this->service()->rotate($actor, Identity::fromString((string) ($uriVariables['id'] ?? '')));
        } else {
            if (!$data instanceof FeedCredentialInput) {
                throw new InvalidInput('request.invalid');
            }
            $scope = new FeedScope(
                $data->kind, null === $data->target ? null : Identity::fromString($data->target), $data->favoritesOnly,
                null === $data->context ? null : Identity::fromString($data->context), $data->timezone, $data->locale,
            );
            $issued = $this->service()->issue($actor, $scope, $this->expiry($data->expiresAt));
        }

        return FeedCredentialResource::from($issued->credential, $issued->secret->reveal());
    }

    private function emptyBody(): void
    {
        if ('' !== $this->context->request()->getContent()) {
            throw new InvalidInput('request.invalid');
        }
    }

    private function expiry(?string $wire): ?DateTimeImmutable
    {
        if (null === $wire) {
            return null;
        }
        if (!preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,6})?Z\z/', $wire)) {
            throw new InvalidInput('feed.invalid_expiry');
        }
        $date = DateTimeImmutable::createFromFormat(
            str_contains($wire, '.') ? '!Y-m-d\TH:i:s.u\Z' : '!Y-m-d\TH:i:s\Z',
            $wire,
            new DateTimeZone('UTC'),
        );
        $errors = DateTimeImmutable::getLastErrors();
        if (false === $date || (false !== $errors && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new InvalidInput('feed.invalid_expiry');
        }

        return $date;
    }
}
