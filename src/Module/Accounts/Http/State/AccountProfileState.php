<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\AccountApiInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Http\QuerySyntax;
use Calendify\Core\Module\Accounts\Http\Resource\AccountPatchInput;
use Calendify\Core\Module\Accounts\Http\Resource\AccountProfileResource;
use Calendify\Core\Shared\Http\ApiContext;
use Calendify\Core\Shared\Http\EntityTags;
use Calendify\Core\Shared\Http\Resource\WriteAcknowledgement;
use Calendify\Core\Shared\Http\WriteState;

/** Common account REST reads and sparse writes translate directly to the same Library operation.
 * @implements ProviderInterface<AccountProfileResource>
 * @implements ProcessorInterface<mixed,WriteAcknowledgement>
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class AccountProfileState implements ProviderInterface, ProcessorInterface
{
    public function __construct(
        private AccountApiInterface $accounts,
        private ApiContext $context,
        private WriteState $state,
    ) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): ?AccountProfileResource {
        QuerySyntax::validate($this->context->request(), []);
        $id = Identity::fromString((string) ($uriVariables['id'] ?? ''));
        $profile = $this->accounts->profile($this->context->actor(), $id);
        if (null === $profile) {
            return null;
        }
        $this->context->request()->attributes->set(
            '_calendify_write_etag',
            EntityTags::aggregateTag('account', $id, $profile->version),
        );
        $this->context->request()->attributes->set('_calendify_private_read', true);

        return AccountProfileResource::from($profile);
    }

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function process(
        mixed $data,
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): WriteAcknowledgement {
        if (!$data instanceof AccountPatchInput || [] !== $this->context->request()->query->all()
            || $this->context->request()->headers->has('If-None-Match')) {
            throw new InvalidInput('request.invalid');
        }
        $id = Identity::fromString((string) ($uriVariables['id'] ?? ''));
        $version = EntityTags::expectedVersion($this->context->request()->headers->get('If-Match'), 'account', $id);
        $saved = $this->accounts->update($this->context->actor(true), $id, $version, $data->definition());
        $this->state->expose($saved);
        $this->context->request()->attributes->set(
            '_calendify_content_location',
            $this->context->accountLocation((string) $id),
        );

        return new WriteAcknowledgement((string) $saved->id, $saved->version);
    }
}
