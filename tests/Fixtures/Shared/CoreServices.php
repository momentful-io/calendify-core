<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Shared;

use Calendify\Core\Api;
use Calendify\Core\Api\PersonalUse\Configuration\StreamProfile;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Extension\Builtin\Discovery\BuiltinDiscoveryProvider;
use Calendify\Core\Extension\Builtin\Export\CalendarFormatter;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Extension\Builtin\Time\RecurrenceRuleProvider;
use Calendify\Core\Extension\Builtin\Time\RelativeRuleProvider;
use Calendify\Core\Extension\Builtin\Type\CalendarType;
use Calendify\Core\Extension\Builtin\Type\EntryType;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Extension\Builtin\Type\ProgrammeType;
use Calendify\Core\Extension\Builtin\Type\ScheduleType;
use Calendify\Core\Extension\Builtin\Type\SessionType;
use Calendify\Core\Extension\Contract\Discovery\DiscoveryProvider;
use Calendify\Core\Extension\Contract\Export\PublicationFormatter;
use Calendify\Core\Extension\Contract\Time\TimeRuleProvider;
use Calendify\Core\Extension\Contract\Type\PublicationTypeProvider;
use Calendify\Core\Integration\Contract\IdentityAccess\AccountStateCleanup;
use Calendify\Core\Integration\Contract\Media\OriginalPrivacyStorage;
use Calendify\Core\Integration\Contract\Media\OriginalStorage;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Module\Accounts\Administration\AccountAdministration;
use Calendify\Core\Module\Accounts\Administration\ProviderRoleRequests;
use Calendify\Core\Module\Accounts\Administration\RoleAssignments;
use Calendify\Core\Module\Accounts\Administration\RoleDefinitions;
use Calendify\Core\Module\Accounts\Authentication\NativeSessionWrites;
use Calendify\Core\Module\Accounts\Clients\ClientCredentials;
use Calendify\Core\Module\Accounts\Clients\ServiceAccounts;
use Calendify\Core\Module\Accounts\Ownership\Ownership;
use Calendify\Core\Module\Accounts\Ownership\OwnershipAcceptance;
use Calendify\Core\Module\Accounts\Ownership\OwnershipProposals;
use Calendify\Core\Module\Accounts\Ownership\OwnershipRoles;
use Calendify\Core\Module\Accounts\Profile\ProfileAddresses;
use Calendify\Core\Module\Calendar\Export\PublicationExports;
use Calendify\Core\Module\Calendar\Preparation\CandidateRecovery;
use Calendify\Core\Module\Calendar\Read\CalendarHistory;
use Calendify\Core\Module\Calendar\Read\CalendarOccurrences;
use Calendify\Core\Module\Calendar\Read\CollectionOccurrences;
use Calendify\Core\Module\Calendar\Read\SeriesOccurrences;
use Calendify\Core\Module\Catalogue\Read\CatalogueReader;
use Calendify\Core\Module\Catalogue\Read\CrawlerReader;
use Calendify\Core\Module\Catalogue\Read\DiscoveryReader;
use Calendify\Core\Module\Catalogue\Read\ProgrammeReader;
use Calendify\Core\Module\Media\Image\ImageProcessor;
use Calendify\Core\Module\Media\Media;
use Calendify\Core\Module\Media\MediaAssets;
use Calendify\Core\Module\Media\MediaAvatars;
use Calendify\Core\Module\Media\MediaChoices;
use Calendify\Core\Module\Media\MediaDelivery;
use Calendify\Core\Module\Media\MediaPresentation;
use Calendify\Core\Module\Media\MediaPreviews;
use Calendify\Core\Module\Media\MediaUses;
use Calendify\Core\Module\Operations\DataRetention;
use Calendify\Core\Module\Operations\Diagnostics;
use Calendify\Core\Module\Operations\ServingAdmission;
use Calendify\Core\Module\Operations\Setup\Installer;
use Calendify\Core\Module\Operations\Setup\PreparationMaintenance;
use Calendify\Core\Module\Operations\Setup\TimeDataUpgrade;
use Calendify\Core\Module\Personal\Evaluation\PersonalEvaluation;
use Calendify\Core\Module\Personal\Evaluation\RunEvaluation;
use Calendify\Core\Module\Personal\PersonalMarks;
use Calendify\Core\Module\Personal\Preparation\PreparedPersonalSelection;
use Calendify\Core\Module\Personal\PrivateFeeds;
use Calendify\Core\Module\Personal\ProgrammeRuns;
use Calendify\Core\Module\Personal\Read\ForegroundNotifications;
use Calendify\Core\Module\Personal\Read\PersonalOccurrences;
use Calendify\Core\Module\Personal\Read\RunOccurrences;
use Calendify\Core\Module\Privacy\Media\ErasureOriginalCleanup;
use Calendify\Core\Module\Publishing\Categories;
use Calendify\Core\Module\Publishing\Collections;
use Calendify\Core\Module\Publishing\EditorialWorkspace;
use Calendify\Core\Module\Publishing\Entries;
use Calendify\Core\Module\Publishing\Locations;
use Calendify\Core\Module\Publishing\Membership\Memberships;
use Calendify\Core\Module\Publishing\Moderation;
use Calendify\Core\Module\Publishing\ModerationInspection;
use Calendify\Core\Module\Publishing\People;
use Calendify\Core\Module\Publishing\PublicationDeletion;
use Calendify\Core\Module\Publishing\PublicationEdits;
use Calendify\Core\Module\Publishing\PublicationStates;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Orchestration\Publications;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Log\JsonFileLogger;
use Calendify\Core\Shared\Security\SignedReadCursor;
use Closure;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Test subject construction only. Supported package consumers use CalendifyCoreBundle.
 * Registry instances are shared within the factory. Methods return only public contracts.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class CoreServices
{
    private TypeRegistry $types;
    private RuleRegistry $rules;
    private ContainerBuilder $injectedServices;

    /**
     * @param iterable<PublicationTypeProvider> $types Built-ins by default; supply the complete installed catalogue when extending
     * @param iterable<TimeRuleProvider> $rules Built-ins by default; class/version identity remains part of the existing fingerprint
     */
    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
        iterable $types = [
            new EventType(),
            new CalendarType(),
            new ScheduleType(),
            new SessionType(),
            new ProgrammeType(),
            new EntryType(),
        ],
        iterable $rules = [new FixedRuleProvider(), new RelativeRuleProvider(), new RecurrenceRuleProvider()],
        private CoreConfiguration $configuration = new CoreConfiguration(),
    ) {
        $this->rules = new RuleRegistry($rules);
        $this->types = new TypeRegistry(
            $types,
            $configuration->recurrenceFrequencies,
            $configuration->recurrenceByType,
            isset($this->rules->preparationVersions()['calendify.recurrence']),
        );
        FixturePolicies::configure(
            $connection,
            [
                'types' => $this->types,
                'providers' => $this->rules,
                'clock' => $clock,
                'inheritanceScope' => $configuration->inheritanceScope,
            ] + (null === $configuration->capabilities ? [] : ['capabilities' => $configuration->capabilities]),
        );
        $this->injectedServices = InjectedServices::forConnection($connection);
    }

    /** @param Closure(Api\Value\Identity,string):string $links Trusted consuming-application links. */
    public static function publicationFormatter(Closure $links): PublicationFormatter
    {
        return new CalendarFormatter($links);
    }

    public function resources(
        ?Api\Temporal\CollectionOccurrencesInterface $occurrences = null,
        ?Api\IdentityAccess\SocialHumanAccessInterface $sessions = null,
        ?Api\IdentityAccess\ClientAccessInterface $clientTokens = null,
        ?Api\PersonalUse\PersonalStreamReaderInterface $personalStream = null,
        ?Api\Media\MediaApiInterface $media = null,
        ?Api\Publishing\CatalogueReaderInterface $catalogue = null,
    ): Api\CalendifyApi {
        $config = $this->configuration;

        return new Api\CalendifyApi(
            publications: $this->publicationStates(),
            collections: new Collections(
                ...
                [
                    ...$this->authoredOperations('collection'),
                    InjectedServices::make(
                        Memberships::class,
                        [
                            $this->connection,
                            $this->clock,
                            $this->types,
                            $config->maxMembers,
                            $config->topologyTimeoutSeconds,
                            $config->inheritanceScope,
                        ],
                        $this->injectedServices,
                    ),
                    $catalogue,
                ],
            ),
            entries: new Entries(...[...$this->authoredOperations('content'), $catalogue]),
            deletions: $this->deletions(),
            accounts: InjectedServices::make(
                Accounts::class,
                [$this->connection, $this->clock],
                $this->injectedServices,
            ),
            editorial: $this->editorialWorkspace(),
            series: $this->seriesOccurrences(),
            occurrences: $occurrences,
            personalStream: $personalStream,
            media: $media,
            ownership: $this->ownership(),
            authentication: new Api\Authentication(apiSessions: $sessions, clientTokens: $clientTokens),
        );
    }

    /** Publication state is separate from authored entry/collection data. */
    public function publicationStates(): Api\Publishing\PublicationStateApiInterface
    {
        [$reads, $edits] = $this->authoredOperations(null);

        return new PublicationStates($reads, $edits);
    }

    /** @return array{Publications, PublicationEdits, PublicationDeletion} */
    private function authoredOperations(?string $kind): array
    {
        $config = $this->configuration;

        return [
            InjectedServices::make(
                Publications::class,
                [
                    $this->connection,
                    $this->clock,
                    $this->types,
                    $config->maxCollectionsPerPublisher,
                    $config->inheritanceScope,
                    $config->maxMembers,
                    $config->topologyTimeoutSeconds,
                    $this->rules,
                    'expectedKind' => null === $kind
                        ? null
                        : Api\Publishing\Value\Publication\PublicationKind::from(
                            $kind,
                        ),
                ],
                $this->injectedServices,
            ),
            InjectedServices::make(
                PublicationEdits::class,
                [
                    $this->connection,
                    $this->clock,
                    $this->types,
                    $config->inheritanceScope,
                    $this->rules,
                    'expectedKind' => null === $kind
                        ? null
                        : Api\Publishing\Value\Publication\PublicationKind::from(
                            $kind,
                        ),
                ],
                $this->injectedServices,
            ),
            InjectedServices::make(
                PublicationDeletion::class,
                [
                    $this->connection,
                    $this->clock,
                    $this->types,
                    $config->inheritanceScope,
                    'expectedKind' => null === $kind
                        ? null
                        : Api\Publishing\Value\Publication\PublicationKind::from(
                            $kind,
                        ),
                ],
                $this->injectedServices,
            ),
        ];
    }

    /** Explicit mixed-resource deletion retains current grants, references, versions and replay. */
    public function deletions(): Api\Publishing\DeletionApiInterface
    {
        return InjectedServices::make(
            PublicationDeletion::class,
            [$this->connection, $this->clock, $this->types, $this->configuration->inheritanceScope],
            $this->injectedServices,
        );
    }

    public function editorialWorkspace(): Api\Publishing\EditorialWorkspaceInterface
    {
        return InjectedServices::make(
            EditorialWorkspace::class,
            [$this->connection, $this->types, 'inheritanceScope' => $this->configuration->inheritanceScope],
            $this->injectedServices,
        );
    }

    public function seriesOccurrences(?ReadPolicy $policies = null): Api\Temporal\SeriesOccurrencesInterface
    {
        return InjectedServices::make(
            SeriesOccurrences::class,
            [$this->connection, $this->clock, $this->rules, 'policies' => $policies],
            $this->injectedServices,
        );
    }

    public function ownership(): Api\IdentityAccess\OwnershipInterface
    {
        return new Ownership(
            InjectedServices::make(
                OwnershipProposals::class,
                [$this->connection, $this->clock, $this->types],
                $this->injectedServices,
            ),
            InjectedServices::make(
                OwnershipAcceptance::class,
                [$this->connection, $this->clock, $this->types],
                $this->injectedServices,
            ),
            InjectedServices::make(OwnershipRoles::class, [$this->connection, $this->types], $this->injectedServices),
        );
    }

    public function categories(): Api\Publishing\CategoryApiInterface
    {
        return InjectedServices::make(
            Categories::class,
            [$this->connection, $this->clock, $this->types],
            $this->injectedServices,
        );
    }

    public function people(): Api\Publishing\PeopleApiInterface
    {
        return InjectedServices::make(
            People::class,
            [
                $this->connection,
                $this->clock,
                $this->types,
                Api\Publishing\Configuration\InheritanceScope::SamePublisher === $this->configuration->inheritanceScope,
            ],
            $this->injectedServices,
        );
    }

    public function locations(): Api\Publishing\LocationApiInterface
    {
        return InjectedServices::make(
            Locations::class,
            [$this->connection, $this->clock, $this->types],
            $this->injectedServices,
        );
    }

    public function profileAddresses(): Api\IdentityAccess\ProfileAddressesInterface
    {
        return InjectedServices::make(ProfileAddresses::class, [$this->connection], $this->injectedServices);
    }

    public function crawlerReader(): Api\Publishing\CrawlerReaderInterface
    {
        return InjectedServices::make(
            CrawlerReader::class,
            [
                $this->connection,
                $this->types,
                Api\Publishing\Configuration\InheritanceScope::SamePublisher === $this->configuration->inheritanceScope,
            ],
            $this->injectedServices,
        );
    }

    public function catalogueReader(
        #[SensitiveParameter]
        string $cursorKey,
    ): Api\Publishing\CatalogueReaderInterface {
        return $this->catalogue($cursorKey);
    }

    private function catalogue(string $cursorKey): CatalogueReader
    {
        return InjectedServices::catalogue(
            $this->connection,
            $this->types,
            new SignedReadCursor($this->clock, $cursorKey),
            $this->rules,
            Api\Publishing\Configuration\InheritanceScope::SamePublisher === $this->configuration->inheritanceScope,
            clock: $this->clock,
            container: $this->injectedServices,
        );
    }

    /** @param iterable<Api\Publishing\Configuration\DiscoverySection>|null $sections
     * @param iterable<DiscoveryProvider> $providers additional installed providers
     */
    public function discoveryReader(
        #[SensitiveParameter]
        string $cursorKey,
        ?iterable $sections = null,
        iterable $providers = [],
    ): Api\Publishing\DiscoveryReaderInterface {
        $sections ??= array_map(
            Api\Publishing\Configuration\DiscoverySection::fromArray(...),
            Api\Publishing\Configuration\DiscoverySection::defaults(),
        );

        return new DiscoveryReader(
            $this->catalogue($cursorKey),
            $sections,
            [...BuiltinDiscoveryProvider::defaults(), ...$providers],
            $this->configuration->defaultLocale,
        );
    }

    public function programmeReader(
        #[SensitiveParameter]
        string $cursorKey,
    ): Api\Publishing\ProgrammeReaderInterface {
        return InjectedServices::make(
            ProgrammeReader::class,
            [$this->connection, $this->types, $this->rules, new SignedReadCursor($this->clock, $cursorKey)],
            $this->injectedServices,
        );
    }

    public function collectionOccurrences(
        #[SensitiveParameter]
        string $cursorKey,
        ?ReadPolicy $policies = null,
        int $maxWindowDays = 366,
    ): Api\Temporal\CollectionOccurrencesInterface {
        return InjectedServices::make(
            CollectionOccurrences::class,
            [
                InjectedServices::make(
                    CalendarOccurrences::class,
                    [
                        $this->connection,
                        $this->clock,
                        $this->rules,
                        'readLimits' => new Api\Temporal\Configuration\ReadLimits($maxWindowDays),
                        'policies' => $policies,
                    ],
                    $this->injectedServices,
                ),
                $this->types,
                new SignedReadCursor($this->clock, $cursorKey),
                new Api\Temporal\Configuration\ReadLimits($maxWindowDays),
                InjectedServices::make(
                    CalendarHistory::class,
                    [
                        $this->connection,
                        $this->clock,
                        $this->rules,
                        $this->types,
                        new SignedReadCursor($this->clock, $cursorKey),
                        $policies,
                    ],
                    $this->injectedServices,
                ),
            ],
            $this->injectedServices,
        );
    }

    public function personalStreamReader(
        #[SensitiveParameter]
        string $cursorKey,
        ?ReadPolicy $policies = null,
        ?StreamProfile $profile = null,
        int $maxWindowDays = 366,
    ): Api\PersonalUse\PersonalStreamReaderInterface {
        $evaluation = InjectedServices::make(
            PersonalEvaluation::class,
            [$this->rules, $this->types],
            $this->injectedServices,
        );
        $prepared = InjectedServices::make(
            PreparedPersonalSelection::class,
            [$this->rules, $this->types, $evaluation],
            $this->injectedServices,
        );

        return InjectedServices::personalStream(
            InjectedServices::make(
                PersonalOccurrences::class,
                [
                    $this->connection,
                    $evaluation,
                    $prepared,
                    InjectedServices::make(
                        CandidateRecovery::class,
                        [$this->connection, $this->clock, $this->rules],
                        $this->injectedServices,
                    ),
                    new Api\Temporal\Configuration\ReadLimits($maxWindowDays),
                    $policies,
                    $profile,
                    $this->clock,
                ],
                $this->injectedServices,
            ),
            $this->types,
            new SignedReadCursor($this->clock, $cursorKey),
            $maxWindowDays,
            container: $this->injectedServices,
        );
    }

    /** @param array<string,array<string,string>> $systemMessages */
    public function foregroundNotifications(
        int $reminderMinutes = 10,
        array $systemMessages = [],
    ): Api\PersonalUse\ForegroundNotificationsInterface {
        return InjectedServices::make(
            ForegroundNotifications::class,
            [
                $this->connection,
                $this->clock,
                InjectedServices::make(
                    PersonalEvaluation::class,
                    [$this->rules, $this->types],
                    $this->injectedServices,
                ),
                $reminderMinutes,
                $systemMessages,
            ],
            $this->injectedServices,
        );
    }

    /** The caller supplies a formatter with its own trusted link policy. */
    public function publicationExports(
        PublicationFormatter $formatter,
        ?ReadPolicy $policies = null,
        ?Api\Temporal\Configuration\ExportPolicy $exportPolicy = null,
    ): Api\Temporal\PublicationExportsInterface {
        return $this->exportProcessor($formatter, $policies, $exportPolicy);
    }

    private function exportProcessor(
        PublicationFormatter $formatter,
        ?ReadPolicy $policies,
        ?Api\Temporal\Configuration\ExportPolicy $exportPolicy = null,
    ): PublicationExports {
        $source = InjectedServices::make(
            CalendarOccurrences::class,
            [
                $this->connection,
                $this->clock,
                $this->rules,
                'readLimits' => new Api\Temporal\Configuration\ReadLimits(
                    Api\Temporal\Value\Window\ReadWindow::MAX_DAYS,
                ),
                'policies' => $policies,
            ],
            $this->injectedServices,
        );
        $evaluation = InjectedServices::make(
            PersonalEvaluation::class,
            [$this->rules, $this->types],
            $this->injectedServices,
        );
        $prepared = InjectedServices::make(
            PreparedPersonalSelection::class,
            [$this->rules, $this->types, $evaluation],
            $this->injectedServices,
        );

        return InjectedServices::make(
            PublicationExports::class,
            [
                $source,
                $this->types,
                $this->rules,
                $formatter,
                $source->forContent(),
                InjectedServices::make(
                    PersonalOccurrences::class,
                    [
                        $this->connection,
                        $evaluation,
                        $prepared,
                        InjectedServices::make(
                            CandidateRecovery::class,
                            [$this->connection, $this->clock, $this->rules],
                            $this->injectedServices,
                        ),
                        new Api\Temporal\Configuration\ReadLimits(Api\Temporal\Value\Window\ReadWindow::MAX_DAYS),
                        $policies,
                        'clock' => $this->clock,
                    ],
                    $this->injectedServices,
                ),
                'policy' => $exportPolicy ?? new Api\Temporal\Configuration\ExportPolicy(),
            ],
            $this->injectedServices,
        );
    }

    public function privateFeeds(
        PublicationFormatter $formatter,
        ?ReadPolicy $policies = null,
    ): Api\PersonalUse\PrivateFeedsInterface {
        return InjectedServices::make(
            PrivateFeeds::class,
            [$this->connection, $this->clock, $this->exportProcessor($formatter, $policies)],
            $this->injectedServices,
        );
    }

    public function personalMarks(): Api\PersonalUse\PersonalMarksInterface
    {
        return InjectedServices::make(
            PersonalMarks::class,
            [$this->connection, $this->clock, $this->types, $this->rules],
            $this->injectedServices,
        );
    }

    public function programmeRuns(): Api\PersonalUse\ProgrammeRunsInterface
    {
        return InjectedServices::make(
            ProgrammeRuns::class,
            [$this->connection, $this->clock, $this->types, $this->rules],
            $this->injectedServices,
        );
    }

    public function runOccurrences(): Api\Temporal\RunOccurrencesInterface
    {
        return InjectedServices::make(
            RunOccurrences::class,
            [
                $this->connection,
                InjectedServices::make(RunEvaluation::class, [$this->rules, $this->types], $this->injectedServices),
            ],
            $this->injectedServices,
        );
    }

    public function moderation(): Api\Operations\ModerationInterface
    {
        return InjectedServices::make(Moderation::class, [$this->connection, $this->clock], $this->injectedServices);
    }

    public function moderationInspection(): Api\Operations\ModerationInspectionInterface
    {
        return InjectedServices::make(
            ModerationInspection::class,
            [$this->connection, $this->clock, $this->types],
            $this->injectedServices,
        );
    }

    public function roleAssignments(): Api\IdentityAccess\RoleAssignmentsInterface
    {
        return InjectedServices::make(
            RoleAssignments::class,
            [$this->connection, $this->clock],
            $this->injectedServices,
        );
    }

    public function media(
        OriginalStorage $storage,
        Api\Media\Configuration\MediaPolicy $policy = new Api\Media\Configuration\MediaPolicy(),
    ): Api\Media\MediaApiInterface {
        $images = new ImageProcessor($policy);
        $presentation = InjectedServices::make(
            MediaPresentation::class,
            [$this->connection, $storage, $images, $policy],
            $this->injectedServices,
        );

        return new Media(
            InjectedServices::make(
                MediaAssets::class,
                [$this->connection, $this->clock, $storage, $images, $policy],
                $this->injectedServices,
            ),
            InjectedServices::make(
                MediaUses::class,
                [$this->connection, $this->clock, $this->types],
                $this->injectedServices,
            ),
            InjectedServices::make(
                MediaDelivery::class,
                [$this->connection, $presentation, $this->configuration->inheritanceScope],
                $this->injectedServices,
            ),
            InjectedServices::make(
                MediaAvatars::class,
                [$this->connection, $this->clock, $presentation, $policy],
                $this->injectedServices,
            ),
            InjectedServices::make(MediaChoices::class, [$this->connection], $this->injectedServices),
            InjectedServices::make(MediaPreviews::class, [$this->connection, $presentation], $this->injectedServices),
        );
    }

    public function mediaMaintenance(
        OriginalStorage $storage,
        Api\Media\Configuration\MediaPolicy $policy = new Api\Media\Configuration\MediaPolicy(),
    ): Api\Operations\MediaMaintenanceInterface {
        return InjectedServices::make(
            MediaAssets::class,
            [$this->connection, $this->clock, $storage, new ImageProcessor($policy), $policy],
            $this->injectedServices,
        );
    }

    /** Trusted installed original-store cleanup; include it consistently in erasure planning,
     * confirmation and recovery registrations. This does not grant an HTTP caller file access.
     */
    public function erasureOriginals(
        OriginalPrivacyStorage $storage,
        Api\Media\Configuration\MediaPolicy $policy = new Api\Media\Configuration\MediaPolicy(),
    ): AccountStateCleanup {
        return InjectedServices::make(
            ErasureOriginalCleanup::class,
            [$this->connection, $this->clock, $storage, new ImageProcessor($policy), $policy],
            $this->injectedServices,
        );
    }

    public function servingAdmission(): Api\Host\ServingAdmissionInterface
    {
        return InjectedServices::make(ServingAdmission::class, [$this->connection], $this->injectedServices);
    }

    public function diagnostics(JsonFileLogger $logs): Api\Operations\DiagnosticsInterface
    {
        return InjectedServices::make(
            Diagnostics::class,
            [$this->connection, $this->clock, $logs],
            $this->injectedServices,
        );
    }

    public function dataRetention(): Api\Operations\DataRetentionInterface
    {
        return InjectedServices::make(DataRetention::class, [$this->connection, $this->clock], $this->injectedServices);
    }

    public function nativeSessionWrites(): Api\Host\GuardedSessionWritesInterface
    {
        return InjectedServices::make(NativeSessionWrites::class, [$this->connection], $this->injectedServices);
    }

    public function accountAdministration(): Api\IdentityAccess\AccountAdministrationInterface
    {
        return InjectedServices::make(
            AccountAdministration::class,
            [$this->connection, $this->clock],
            $this->injectedServices,
        );
    }

    public function roleDefinitions(): Api\IdentityAccess\RoleDefinitionsInterface
    {
        return InjectedServices::make(RoleDefinitions::class, [$this->connection], $this->injectedServices);
    }

    public function providerRoleRequests(
        bool $acceptRequests = true,
        int $dailyMaximum = 3,
    ): Api\IdentityAccess\ProviderRoleRequestsInterface {
        return InjectedServices::make(
            ProviderRoleRequests::class,
            [$this->connection, $this->clock, $acceptRequests, $dailyMaximum],
            $this->injectedServices,
        );
    }

    public function serviceAccounts(): Api\IdentityAccess\ServiceAccountsInterface
    {
        return InjectedServices::make(
            ServiceAccounts::class,
            [$this->connection, $this->clock],
            $this->injectedServices,
        );
    }

    public function clientCredentials(int $maximumLifetimeSeconds): Api\IdentityAccess\ClientCredentialsInterface
    {
        return InjectedServices::make(
            ClientCredentials::class,
            [$this->connection, $maximumLifetimeSeconds],
            $this->injectedServices,
        );
    }

    public function installation(): Api\Operations\InstallationInterface
    {
        return InjectedServices::make(Installer::class, [$this->connection, $this->clock], $this->injectedServices);
    }

    public function preparationMaintenance(): Api\Operations\PreparationMaintenanceInterface
    {
        return InjectedServices::make(
            PreparationMaintenance::class,
            [$this->connection, $this->clock, $this->rules],
            $this->injectedServices,
        );
    }

    public function timeDataUpgrade(): Api\Operations\TimeDataUpgradeInterface
    {
        return InjectedServices::make(
            TimeDataUpgrade::class,
            [$this->connection, $this->clock, $this->rules],
            $this->injectedServices,
        );
    }
}
