<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Media\Dto\MediaBytes;
use Calendify\Core\Api\Media\Dto\MediaText;
use Calendify\Core\Api\Media\Dto\MediaView;
use Calendify\Core\Api\Publishing\Configuration\InheritanceScope;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Media\Persistence\MediaUseQueries;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Orchestration\TransactionManager;

/** Current item-local audience and rights precede all original access through authorized SELECTs.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class MediaDelivery
{
    public function __construct(
        private MediaPresentation $presentation,
        private InheritanceScope $inheritanceScope,
        private TransactionManager $transactionManager,
        private PublicationAccess $publicationAccess,
        private MediaUseQueries $mediaUseQueries,
    ) {}

    /** @return list<MediaView>|null */
    public function publication(
        ?AuthenticatedAccount $actor,
        Identity $publication,
        string $locale,
        ?string $resource = null,
    ): ?array {
        new MediaText($locale);

        return $this->transactionManager->read(function () use ($actor, $publication, $locale, $resource): ?array {
            $context = $this->context($actor, $publication, $locale, $resource);
            if (null === $context) {
                return null;
            }
            [$rows, $locales] = $context;
            $result = [];
            foreach ($rows as $row) {
                $view = $this->presentation->view($row, $locales);
                if (null !== $view) {
                    $result[] = $view;
                }
            }

            return $result;
        });
    }

    /** @return array{list<array<string,mixed>>,list<string>}|null */
    private function context(
        ?AuthenticatedAccount $actor,
        Identity $publication,
        string $locale,
        ?string $resource,
    ): ?array {
        $access = $this->publicationAccess;
        $account = $access->actor($actor);
        $row = $access->visibleTarget(
            $access->metadata(
                $publication,
                mainConsistency: InheritanceScope::SamePublisher === $this->inheritanceScope,
                registered: null !== $account,
            ),
            $account,
            $publication,
        );
        if (false === $row || !PublicationAccess::matchesResource($row, $resource)) {
            return null;
        }
        $locales = MediaPresentation::locales($locale, (string) $row['default_locale']);
        $rows = $this->mediaUseQueries->rows((string) $row['id']);
        if (count($rows) > 128) {
            throw new OperationFailed('media.use_limit');
        }
        $selected = [];
        foreach ($locales as $candidate) {
            foreach ($rows as $use) {
                if ($candidate === strtolower((string) $use['locale'])) {
                    $selected[(string) $use['slot_key']] ??= $use;
                }
            }
        }
        ksort($selected, SORT_STRING);

        return [array_values($selected), $locales];
    }

    public function rendition(
        ?AuthenticatedAccount $actor,
        Identity $publication,
        string $slot,
        string $locale,
        int $maximumSize,
        ?string $resource = null,
    ): ?MediaBytes {
        new MediaText($locale);
        if (!preg_match('/\A[a-z][a-z0-9_.-]{0,95}\z/', $slot) || $maximumSize < 1 || $maximumSize > 2048) {
            throw new InvalidInput('media.invalid_rendition');
        }

        return $this->transactionManager->read(
            function () use ($actor, $publication, $slot, $locale, $maximumSize, $resource): ?MediaBytes {
                $context = $this->context($actor, $publication, $locale, $resource);
                if (null === $context) {
                    return null;
                }
                [$rows, $locales] = $context;
                foreach ($rows as $row) {
                    if ($slot === $row['slot_key']) {
                        return $this->presentation->render($row, $locales, $maximumSize);
                    }
                }

                return null;
            },
        );
    }
}
