<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\IdentityAccess\AccountApiInterface;
use Calendify\Core\Integration\Http\CatalogueQueryInput;
use Calendify\Core\Module\Accounts\Http\Resource\CurrentAccountResource;
use Calendify\Core\Shared\Http\ApiContext;

/** Current interactive identity and display preferences; no credential or contact data.
 * @implements ProviderInterface<CurrentAccountResource>
 */
final readonly class CurrentAccountProvider implements ProviderInterface
{
    public function __construct(private AccountApiInterface $accounts, private ApiContext $context) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): CurrentAccountResource
    {
        $this->context->unconditional();
        CatalogueQueryInput::query($this->context->request(), []);
        $view = $this->accounts->context($this->context->actor(true));
        $this->context->request()->attributes->set('_calendify_private_read', true);

        return new CurrentAccountResource(
            (string) $view->identity->id,
            $view->identity->username,
            $view->display->displayName,
            $view->display->version,
            $view->display->preferences,
            $view->display->hasAvatar,
            $view->identity->canCreatePublisher,
        );
    }
}
