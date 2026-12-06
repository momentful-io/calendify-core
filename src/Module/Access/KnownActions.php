<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Access;

use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Shared\Extension\TypeRegistry;

/** All permission actions of an installation: Core actions and the actions that installed types declare.
 * @internal
 */
final readonly class KnownActions
{
    public function __construct(private TypeRegistry $types) {}

    /** @return list<array{action:string,description:?string,types:list<array{type:string,purpose:string}>}> */
    public function list(): array
    {
        $actions = [];
        foreach (CoreAction::cases() as $action) {
            $actions[$action->value] = ['action' => $action->value, 'description' => $action->description(), 'types' => []];
        }
        foreach ($this->types->definitions() as $type) {
            $declared = [
                'create' => $type->createAction,
                'manage' => $type->manageAction,
                'publish' => $type->publishAction,
                'website links' => $type->linkAction,
                'locations' => $type->locationAction,
                'people' => $type->personAction,
                'categories' => $type->categoryAction,
                'rooms' => $type->roomAction,
            ];
            foreach ($declared as $purpose => $action) {
                if (null === $action) {
                    continue;
                }
                $actions[$action] ??= ['action' => $action, 'description' => null, 'types' => []];
                $actions[$action]['types'][] = ['type' => $type->key, 'purpose' => $purpose];
            }
        }
        ksort($actions, \SORT_STRING);

        return array_values($actions);
    }
}
