<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Host\Configuration;

use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Extension\Contract\Type\TypeDefinition;

/** Trusted installation function limits, independent of frontend profile names and resource scope. */
final readonly class CoreCapabilities
{
    public function __construct(
        public bool $directory = true,
        public bool $globalCollectionCreation = true,
        public bool $globalCollectionManagement = true,
        public bool $independentContentCreation = true,
        public bool $programmeStarts = true,
        public bool $globalSubscriptions = true,
        public bool $registration = true,
        public bool $socialLogin = true,
        public bool $search = true,
    ) {}

    /** Provider descriptors cover installed extensions as well as built-ins; no type-name switch.
     * @param iterable<TypeDefinition> $types
     *
     * @return array<string,true>
     */
    public function restrictions(iterable $types): array
    {
        $disabled = [];
        foreach (
            [
                'catalogue.read' => $this->directory,
                'discovery.read' => $this->directory,
                'collection.main' => $this->globalCollectionManagement,
                'programme.start' => $this->programmeStarts,
                'account.registration' => $this->registration,
                'social.login' => $this->socialLogin,
                'content.search' => $this->search,
            ] as $operation => $enabled
        ) {
            if (!$enabled) {
                $disabled[$operation] = true;
            }
        }
        foreach ($types as $type) {
            foreach ($this->typeRestrictions($type) as $action) {
                $disabled[$action] = true;
            }
        }
        if (!$this->globalCollectionCreation && !$this->independentContentCreation) {
            $disabled[CoreAction::PublisherCreate->value] = true;
        }
        ksort($disabled, \SORT_STRING);

        return $disabled;
    }

    /** @return list<string> */
    private function typeRestrictions(TypeDefinition $type): array
    {
        $disabled = [];
        if (PublicationKind::Collection === $type->kind && null === $type->contextType) {
            if (!$this->globalCollectionManagement) {
                // Publish grants may be shared with contextual schedules. Creation/editing also
                // requires the type's create/manage action, so retain the shared grant itself.
                $disabled = array_values(array_filter([
                    $type->manageAction,
                    $type->linkAction,
                    $type->locationAction,
                    $type->personAction,
                    $type->categoryAction,
                    $type->roomAction,
                ]));
            }
            if (!$this->globalSubscriptions || !$this->globalCollectionManagement) {
                $disabled[] = $type->key . '.subscribe';
            }
        }
        if (!$this->mayCreate($type)) {
            $disabled[] = $type->createAction;
        }

        return $disabled;
    }

    private function mayCreate(TypeDefinition $type): bool
    {
        if (null !== $type->contextType) {
            return true;
        }

        return PublicationKind::Collection === $type->kind ? $this->globalCollectionCreation && $this->globalCollectionManagement
            : $this->independentContentCreation;
    }
}
