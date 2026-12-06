<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\AccountApiInterface;
use Calendify\Core\Api\IdentityAccess\Dto\AccountRevision;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Http\CatalogueQueryInput;
use Calendify\Core\Integration\Http\QuerySyntax;
use Calendify\Core\Module\Accounts\Http\Resource\AccountRevisionResource;
use Calendify\Core\Module\Accounts\Http\Resource\ManagedAccountInput;
use Calendify\Core\Shared\Http\ApiContext;
use Calendify\Core\Shared\Http\EntityTags;

/** Manage-only revision reads and managed publisher creation; no implicit profile admission.
 * @implements ProviderInterface<AccountRevisionResource>
 * @implements ProcessorInterface<mixed,AccountRevisionResource>
 */
final readonly class ManagedAccountState implements ProviderInterface, ProcessorInterface
{
    public function __construct(private AccountApiInterface $accounts, private ApiContext $context) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): AccountRevisionResource {
        $this->context->unconditional();
        CatalogueQueryInput::query($this->context->request(), []);

        return $this->expose(
            $this->accounts->currentVersion(
                $this->context->actor(true),
                Identity::fromString((string) ($uriVariables['id'] ?? '')),
            ),
        );
    }

    private function expose(AccountRevision $saved): AccountRevisionResource
    {
        $request = $this->context->request();
        $request->attributes->set('_calendify_private_read', true);
        $request->attributes->set(
            '_calendify_write_etag',
            EntityTags::aggregateTag('account', $saved->id, $saved->version),
        );

        return new AccountRevisionResource((string) $saved->id, $saved->version);
    }

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function process(
        mixed $data,
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): AccountRevisionResource {
        $this->context->unconditional();
        QuerySyntax::validate($this->context->request(), [], true);
        if (!$data instanceof ManagedAccountInput) {
            throw new InvalidInput('request.invalid');
        }
        $saved = $this->accounts->createManaged($this->context->actor(true), $data->displayName, $data->visibility);
        $this->context->request()->attributes->set(
            '_calendify_content_location',
            $this->context->accountLocation((string) $saved->id),
        );

        return $this->expose($saved);
    }
}
