<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Publishing\Dto\Participant;
use Calendify\Core\Api\Publishing\Value\Catalogue\PeopleSelection;
use Calendify\Core\Api\Publishing\Value\Catalogue\PersonAssignment;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Extension\Contract\Type\TypeDefinition;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Publishing\Persistence\ContentPersonQueries;
use Calendify\Core\Module\Publishing\Persistence\PersonQueries;

/** Resolves within the caller's locked publication edit, never inferring a field/reuse grant.
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") One of the dependencies is the CoreAction enum.
 */
final readonly class PublicationPeople
{
    public function __construct(
        private ActionAccess $actionAccess,
        private ContentPersonQueries $contentPersonQueries,
        private PersonQueries $personQueries,
    ) {}

    /** Effective provider validation input, under the caller's already-authorized transaction. */
    public function selection(string $content): PeopleSelection
    {
        return new PeopleSelection(
            array_map(
                static fn(Participant $item): PersonAssignment => new PersonAssignment($item->person->id, $item->role),
                $this->contentPersonQueries->forContent($content),
            ),
        );
    }

    public function replace(
        AccountAuthority $account,
        string $publisher,
        TypeDefinition $type,
        string $publication,
        PeopleSelection $selection,
        bool $creating = false,
    ): void {
        $this->requireField($account, $publisher, $type, $publication);
        $assignments = $this->contentPersonQueries;
        foreach ($creating ? [] : $assignments->forContent($publication) as $current) {
            if (!\in_array($current->role, $type->personRoles, true)) {
                throw new OperationFailed('person.unsupported_assignment');
            }
        }
        $people = $this->resolve($account, $publisher, $type, $selection);
        $entries = [];
        foreach ($selection->entries as $position => $entry) {
            $entries[] = [
                'person_id' => $people[(string) $entry->person],
                'role_key' => $entry->role,
                'position' => $position,
            ];
        }
        $assignments->replace($publication, $entries, $creating);
    }

    public function requireField(
        AccountAuthority $account,
        string $publisher,
        TypeDefinition $type,
        string $publication,
    ): void {
        if (PublicationKind::Entry !== $type->kind || null === $type->personAction) {
            throw new OperationFailed('publication.people_not_supported');
        }
        $this->actionAccess->require($account, $type->personAction, $publisher, $publication);
    }

    /** @return array<string,string> */
    private function resolve(
        AccountAuthority $account,
        string $publisher,
        TypeDefinition $type,
        PeopleSelection $selection,
    ): array {
        if ([] !== $selection->entries) {
            $this->actionAccess->require($account, CoreAction::PersonUse->value, $publisher);
        }
        $identities = [];
        foreach ($selection->entries as $entry) {
            if (!\in_array($entry->role, $type->personRoles, true)) {
                throw new InvalidInput('person.role_not_supported');
            }
            $identities[(string) $entry->person] = $entry->person;
        }
        ksort($identities, \SORT_STRING);
        $queries = $this->personQueries;
        $resolved = [];
        foreach ($identities as $key => $identity) {
            $row = $queries->metadata($identity)
                ?: throw new OperationFailed(
                    'resource.not_found',
                    failureKind: FailureKind::NotFound,
                    failureCode: 'resource.not_found',
                );
            if ((string) $row['publisher_id'] !== $publisher) {
                throw new OperationFailed(
                    'resource.not_found',
                    failureKind: FailureKind::NotFound,
                    failureCode: 'resource.not_found',
                );
            }
            $queries->get((string) $row['id']);
            $resolved[$key] = (string) $row['id'];
        }

        return $resolved;
    }
}
