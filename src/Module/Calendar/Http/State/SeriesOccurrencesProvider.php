<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Calendify\Core\Api\Temporal\Configuration\ReadLimits;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Api\Temporal\SeriesOccurrencesInterface;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Window\ViewerWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Http\CatalogueQueryInput;
use Calendify\Core\Module\Calendar\Http\Resource\SeriesOccurrencesResource;
use Calendify\Core\Shared\Http\ApiContext;
use Calendify\Core\Shared\Time\LocalTimeResolver;

/** Bounded direct series evaluation without requiring calendar membership.
 * @implements ProviderInterface<SeriesOccurrencesResource>
 */
final readonly class SeriesOccurrencesProvider implements ProviderInterface
{
    public function __construct(
        private SeriesOccurrencesInterface $occurrences,
        private ApiContext $context,
        private ReadLimits $readLimits = new ReadLimits(),
    ) {}

    /** @return array<string,mixed> */
    private static function item(TemporalOccurrence $item): array
    {
        $target = $item->target;

        return [
            'target' => [
                'publicationId' => (string) $target->publication,
                'seriesId' => null === $target->series ? null : (string) $target->series,
                'originalKey' => $target->originalKey,
                'runId' => null === $target->run ? null : (string) $target->run,
                'placementPath' => null === $target->path ? null : (string) $target->path,
            ],
            'time' => $item->time->columns(),
        ];
    }

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function provide(
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): SeriesOccurrencesResource {
        $this->context->unconditional();
        $query = CatalogueQueryInput::query($this->context->request(), ['dateFrom', 'dateUntil', 'timezone']);
        $timezone = $query['timezone'] ?? 'UTC';
        $zone = (new LocalTimeResolver())->timezone($timezone);
        $window = ViewerWindow::create(
            CivilDate::fromString($query['dateFrom'] ?? ''),
            CivilDate::fromString($query['dateUntil'] ?? ''),
            $zone,
            $this->readLimits->maxWindowDays,
        );
        $id = Identity::fromString((string) ($uriVariables['id'] ?? ''));
        $series = Identity::fromString((string) ($uriVariables['series'] ?? ''));
        $items = $this->occurrences->read($this->context->actor(), $id, $series, $window->evaluation);
        $items = array_values(
            array_filter($items, static fn(TemporalOccurrence $item): bool => $window->contains($item->time)),
        );
        $this->context->request()->attributes->set('_calendify_private_read', true);

        return new SeriesOccurrencesResource(
            (string) $id,
            (string) $series,
            (string) $window->evaluation->dateFrom,
            (string) $window->evaluation->dateUntil,
            $timezone,
            array_map(self::item(...), $items),
        );
    }
}
