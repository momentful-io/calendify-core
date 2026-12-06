<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\State;

use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\Dto\OwnershipOffer;
use Calendify\Core\Api\IdentityAccess\Dto\OwnershipRole;
use Calendify\Core\Api\IdentityAccess\Dto\OwnershipState;
use Calendify\Core\Api\IdentityAccess\OwnershipInterface;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Http\Resource\OwnershipDecisionInput;
use Calendify\Core\Module\Accounts\Http\Resource\OwnershipLeaveInput;
use Calendify\Core\Module\Accounts\Http\Resource\OwnershipOfferResource;
use Calendify\Core\Module\Accounts\Http\Resource\OwnershipProposalInput;
use Calendify\Core\Module\Accounts\Http\Resource\OwnershipReconciliationInput;
use Calendify\Core\Module\Accounts\Http\Resource\OwnershipStateResource;
use Calendify\Core\Shared\Http\ApiContext;

/** The closed DTOs and current Core operations form one transport dispatch boundary.
 * @implements ProcessorInterface<mixed,OwnershipOfferResource|OwnershipStateResource>
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class OwnershipProcessor implements ProcessorInterface
{
    public function __construct(private OwnershipInterface $ownership, private ApiContext $context) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function process(
        mixed $data,
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): OwnershipOfferResource|OwnershipStateResource {
        if (!$operation instanceof HttpOperation || [] !== $this->context->request()->query->all()) {
            throw new InvalidInput('request.invalid');
        }
        $this->context->unconditional();
        $actor = $this->context->actor(true);
        $id = Identity::fromString((string) ($uriVariables['id'] ?? ''));
        if ('/account/ownership-offers/{id}/decision' === $operation->getUriTemplate()
            && $data instanceof OwnershipDecisionInput) {
            $result = match ($data->decision) {
                'accept' => $this->ownership->accept($actor, $id, $data->expectedVersion),
                'withdraw', 'reject' => $this->ownership->close(
                    $actor,
                    $id,
                    $data->expectedVersion,
                    'withdraw' === $data->decision ? 'withdrawn' : 'rejected',
                ),
                default => throw new InvalidInput('request.invalid'),
            };

            return OwnershipOfferResource::from($result);
        }
        $target = new OwnershipTarget((string) ($uriVariables['kind'] ?? ''), $id);
        $result = $this->targetCommand($actor, $target, $data, (string) $operation->getUriTemplate());
        if ($result instanceof OwnershipOffer) {
            $this->context->request()->attributes->set(
                '_calendify_location',
                $this->context->ownershipOfferLocation((string) $result->id),
            );
        }

        return $result instanceof OwnershipState
            ? OwnershipStateResource::from($result)
            : OwnershipOfferResource::from(
                $result,
            );
    }

    private function targetCommand(
        AuthenticatedAccount $actor,
        OwnershipTarget $target,
        mixed $data,
        string $uri,
    ): OwnershipOffer|OwnershipState {
        return match (true) {
            $data instanceof OwnershipProposalInput && str_ends_with($uri, '/proposals') => $this->ownership->propose(
                $actor,
                $target,
                $data->ownershipVersion,
                $data->resourceVersion,
                Identity::fromString($data->recipient),
                $data->mode,
                $this->role($data->roleId, $data->roleVersion),
            ),
            $data instanceof OwnershipReconciliationInput
            && str_ends_with(
                $uri,
                '/reconcile',
            ) => $this->ownership->reconcile(
                $actor,
                $target,
                $data->resourceVersion,
                Identity::fromString($data->recipient),
                $this->role($data->roleId, $data->roleVersion),
            ),
            $data instanceof OwnershipLeaveInput && str_ends_with($uri, '/leave') => $this->ownership->leave(
                $actor,
                $target,
                $data->ownershipVersion,
                $data->resourceVersion,
            ),
            default => throw new InvalidInput('request.invalid'),
        };
    }

    private function role(string $id, string $version): ?OwnershipRole
    {
        if ('' === $id && '' === $version) {
            return null;
        }

        return new OwnershipRole(Identity::fromString($id), $version);
    }
}
