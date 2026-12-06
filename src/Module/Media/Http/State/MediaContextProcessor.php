<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Media\MediaApiInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Http\AccountSettingsPreconditions as AccountSettingsState;
use Calendify\Core\Module\Media\Http\Resource\AccountAvatarResource;
use Calendify\Core\Module\Media\Http\Resource\AvatarInput;
use Calendify\Core\Module\Media\Http\Resource\MediaRemoveUseInput;
use Calendify\Core\Module\Media\Http\Resource\MediaUseInput;
use Calendify\Core\Shared\Http\ApiContext;
use Calendify\Core\Shared\Http\EntityTags;
use Calendify\Core\Shared\Http\Resource\WriteAcknowledgement;
use Calendify\Core\Shared\Http\WriteState;
use LogicException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** @implements ProcessorInterface<mixed,WriteAcknowledgement|AccountAvatarResource>
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class MediaContextProcessor implements ProcessorInterface
{
    public function __construct(
        private ApiContext $context,
        private WriteState $state,
        private AccountSettingsState $accountState,
        private ?string $resource = null,
        private ?MediaApiInterface $media = null,
    ) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function process(
        mixed $data,
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): WriteAcknowledgement|AccountAvatarResource {
        $media = $this->media ?? throw new HttpException(503, 'capability.unavailable');
        $actor = $this->context->actor(true);
        if ([] !== $this->context->request()->query->all()
            || $this->context->request()->headers->has(
                'If-None-Match',
            )) {
            throw new InvalidInput('request.invalid');
        }
        if ($data instanceof AvatarInput) {
            $id = Identity::fromString((string) ($uriVariables['id'] ?? ''));
            $saved = $media->setAvatar(
                $actor,
                $id,
                $this->accountState->versionFor($id),
                null === $data->asset ? null : Identity::fromString($data->asset),
                $data->assetVersion,
            );
            $this->accountState->expose($saved);

            return AccountAvatarResource::from($saved);
        }
        $id = Identity::fromString((string) ($uriVariables['id'] ?? ''));
        if (!in_array($this->resource, ['content', 'collection'], true)) {
            throw new LogicException('api.invalid_authored_resource');
        }
        $version = EntityTags::expectedVersion($this->context->request()->headers->get('If-Match'), 'publication', $id);
        $saved = match (true) {
            $data instanceof MediaUseInput => $media->place($actor, $id, $version, $data->value(), $this->resource),
            $data instanceof MediaRemoveUseInput => $media->removeUse(
                $actor,
                $id,
                $version,
                $data->slot,
                $data->locale,
                $this->resource,
            ),
            default => throw new InvalidInput('request.invalid'),
        };
        $this->state->expose($saved);

        return new WriteAcknowledgement((string) $saved->id, $saved->version);
    }
}
