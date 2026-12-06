<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Publishing\Dto\ContentDetails;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Definition\RelativeTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Extension\Builtin\Time\RecurrenceRuleProvider;
use Calendify\Core\Extension\Builtin\Time\RelativeRuleProvider;
use Calendify\Core\Extension\Contract\Type\ContextTimeInput;
use Calendify\Core\Module\Calendar\Preparation\ClassificationMaintenance;
use Calendify\Core\Module\Publishing\Time\AuthoredRuleWorkflow;
use DateTimeImmutable;

/** Definition fields only: preserve structural links, other translations and moderation.
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") Three of the dependencies are KEY constants of supplied time providers.
 */
final readonly class ImportItemUpdates
{
    public function __construct(
        private Persistence\ImportPublicationQueries $importPublicationQueries,
        private ClassificationMaintenance $classificationMaintenance,
        private AuthoredRuleWorkflow $authoredRuleWorkflow,
    ) {}

    /** @param array<string, mixed> $row
     * @return array{version:string,timeChanged:bool}
     */
    public function replace(array $row, PublicationDraft $draft, Identity $target, DateTimeImmutable $now): array
    {
        if ($draft->time instanceof ContextTimeInput) {
            throw new OperationFailed(
                'import.authored_time_requires_resolution',
                failureCode: 'import.authored_time_requires_resolution',
            );
        }
        $timeChanged = $this->time((string) $row['id'], $draft->time, $target);
        $kind = 'content' === $row['kind'] ? 'content' : 'collection';
        $details = 'content' === $kind ? ($draft->details ?? new ContentDetails())->columns() : [];
        $this->importPublicationQueries->replaceTypedPayload($kind, $draft, $details, $row);
        $text = ['title' => $draft->title, 'summary' => $draft->summary, 'body' => $draft->body];
        $where = ['publication_id' => $row['id'], 'locale' => $draft->locale];
        if (false === $this->importPublicationQueries->existingTextLocale($where)) {
            $this->importPublicationQueries->insertText($where, $text);
        } else {
            $this->importPublicationQueries->replaceText($text, $where);
        }
        $accessChanged = $row['visibility'] !== $draft->visibility || $row['state'] !== $draft->state;
        $this->importPublicationQueries->replacePublicationFields($draft, $accessChanged, $now, $row);

        if ($accessChanged) {
            $this->classificationMaintenance->invalidate([(string) $row['id']]);
        }

        return [
            'version' => (string) $this->importPublicationQueries->versionOf((string) $row['id']),
            'timeChanged' => $timeChanged,
        ];
    }

    private function time(
        string $content,
        FixedTimeDefinition|RelativeTimeDefinition|null $time,
        Identity $target,
    ): bool {
        $rules = $this->importPublicationQueries->managedTimeRules($content);
        $relative = $time instanceof RelativeTimeDefinition;
        $key = $relative ? 'relative' : 'fixed';
        $providers = $relative ? [RelativeRuleProvider::KEY] : [FixedRuleProvider::KEY, RecurrenceRuleProvider::KEY];
        if (\count($rules) > 1 || (isset($rules[0]) && !\in_array($rules[0]['provider_key'], $providers, true))) {
            throw new OperationFailed(
                'import.authored_time_requires_resolution',
                failureCode: 'import.authored_time_requires_resolution',
            );
        }
        if ([] === $rules) {
            if (null !== $time) {
                $this->authoredRuleWorkflow->insert($content, $time, Identity::forSource($target, ['time_rule', $key]));

                return true;
            }

            return false;
        }
        if (null === $time) {
            throw new OperationFailed(
                'import.authored_time_requires_resolution',
                failureCode: 'import.authored_time_requires_resolution',
            );
        }

        return $this->replaceTime($rules[0], $time);
    }

    /** @param array<string,mixed> $rule */
    private function replaceTime(array $rule, FixedTimeDefinition|RelativeTimeDefinition $time): bool
    {
        if (hash_equals((string) $rule['temporal_digest'], $time->digest($time->sourceTimeVersion()))) {
            return false;
        }
        if (false !== $this->importPublicationQueries->managedOverrides([$rule])) {
            throw new OperationFailed(
                'import.authored_time_requires_resolution',
                failureCode: 'import.authored_time_requires_resolution',
            );
        }
        $this->authoredRuleWorkflow->replace($rule, $time);

        return true;
    }
}
