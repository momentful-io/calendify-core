<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Importing;

use Calendify\Core\Api\Operations\Importing\Imports;
use Calendify\Core\Extension\Contract\Import\ContentImporter;
use Calendify\Core\Extension\Contract\Type\PublicationTypeProvider;
use Calendify\Core\Module\Importing\ImportAliases;
use Calendify\Core\Module\Importing\ImportCompletions;
use Calendify\Core\Module\Importing\ImportCompletionWorkflow;
use Calendify\Core\Module\Importing\ImportDocuments;
use Calendify\Core\Module\Importing\ImporterRegistry;
use Calendify\Core\Module\Importing\ImportGraphs;
use Calendify\Core\Module\Importing\ImportInputs;
use Calendify\Core\Module\Importing\ImportItems;
use Calendify\Core\Module\Importing\ImportPreparation;
use Calendify\Core\Module\Importing\ImportReconciliationPlan;
use Calendify\Core\Module\Importing\ImportRetirement;
use Calendify\Core\Module\Importing\ImportRuns;
use Calendify\Core\Module\Importing\ImportRunWorkflow;
use Calendify\Core\Module\Importing\ImportSources;
use Calendify\Core\Orchestration\ImportGraphWorkflow;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Tests\Fixtures\Shared\CoreConfiguration;
use Calendify\Core\Tests\Fixtures\Shared\FixturePolicies;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/**
 * Synthetic import test subjects, shipped with tests and excluded from production dependency autoload.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class ImportServices
{
    /** @param iterable<PublicationTypeProvider> $types
     * @param iterable<ContentImporter> $parsers Supply the complete installed import-provider catalogue
     */
    public function create(
        Connection $connection,
        ClockInterface $clock,
        iterable $types,
        iterable $parsers = [],
        CoreConfiguration $configuration = new CoreConfiguration(),
    ): Imports {
        $registry = new TypeRegistry($types, $configuration->recurrenceFrequencies, $configuration->recurrenceByType);
        FixturePolicies::configure($connection,
            ['types' => $registry, 'clock' => $clock] + (null === $configuration->capabilities ? []
                : ['capabilities' => $configuration->capabilities]),
        );
        $providers = new ImporterRegistry($parsers);
        $graphs = InjectedServices::make(ImportGraphWorkflow::class,
            [
                $connection,
                $registry,
                $clock,
                $configuration->maxCollectionsPerPublisher,
                $configuration->maxMembers,
                $configuration->inheritanceScope,
            ],
        );
        $inputs = InjectedServices::make(ImportInputs::class, [$connection, new ImportPreparation($providers), $graphs],
        );
        $runs = InjectedServices::make(ImportRunWorkflow::class, [$connection, $clock]);

        return new Imports(
            InjectedServices::make(ImportSources::class, [$connection, $clock]),
            InjectedServices::make(ImportItems::class,
                [
                    $connection,
                    $clock,
                    $registry,
                    $configuration->maxCollectionsPerPublisher,
                    $configuration->inheritanceScope,
                ],
            ),
            InjectedServices::make(ImportGraphs::class,
                [
                    'connection' => $connection,
                    'clock' => $clock,
                    'workflow' => InjectedServices::make(ImportGraphWorkflow::class,
                        [
                            $connection,
                            $registry,
                            $clock,
                            $configuration->maxCollectionsPerPublisher,
                            $configuration->maxMembers,
                            $configuration->inheritanceScope,
                        ],
                    ),
                ],
            ),
            InjectedServices::make(ImportDocuments::class,
                [
                    $connection,
                    $providers,
                    InjectedServices::make(ImportGraphs::class,
                        [
                            'connection' => $connection,
                            'clock' => $clock,
                            'workflow' => InjectedServices::make(ImportGraphWorkflow::class,
                                [
                                    $connection,
                                    $registry,
                                    $clock,
                                    $configuration->maxCollectionsPerPublisher,
                                    $configuration->maxMembers,
                                    $configuration->inheritanceScope,
                                ],
                            ),
                        ],
                    ),
                ],
            ),
            $inputs,
            InjectedServices::make(ImportRuns::class, [$connection, $inputs, $runs, $graphs]),
            InjectedServices::make(ImportCompletions::class,
                [
                    $connection,
                    $inputs,
                    InjectedServices::make(ImportCompletionWorkflow::class,
                        [
                            $connection,
                            $runs,
                            InjectedServices::make(ImportReconciliationPlan::class, [$connection, $registry]),
                            InjectedServices::make(ImportRetirement::class, [$connection, $clock, $registry]),
                        ],
                    ),
                ],
            ),
            InjectedServices::make(ImportAliases::class, [$connection, $clock, $registry]),
        );
    }
}
