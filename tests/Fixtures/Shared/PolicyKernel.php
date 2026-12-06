<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Shared;

use Calendify\Core\Api\IdentityAccess\NativeSessionsInterface;
use Calendify\Core\Api\PersonalUse\ForegroundNotificationsInterface;
use Calendify\Core\Api\Publishing\DiscoveryReaderInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\CalendifyCoreBundle;
use Calendify\Core\Extension\Builtin\Export\CalendarFormatter;
use Calendify\Core\Extension\Contract\Export\PublicationFormatter;
use Calendify\Core\Integration\Contract\IdentityAccess\ConfirmationDelivery;
use Calendify\Core\Tests\Fixtures\Accounts\RecordingConfirmations;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;

/** No UI/API, account activation, private store or reachable database. */
final class PolicyKernel extends Kernel
{
    use MicroKernelTrait;

    public function __construct(
        private readonly string $root,
        private readonly bool $accounts = false,
        private readonly bool $interactiveAccountFeatures = false,
    ) {
        parent::__construct('test_policy_' . substr(hash('sha256', $root), 0, 12), false);
    }

    public static function formatter(): PublicationFormatter
    {
        return new CalendarFormatter(
            static fn(Identity $id, string $locale): string => 'https://synthetic.invalid/' . rawurlencode($locale)
                . '/' . $id,
        );
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new CalendifyCoreBundle();
    }

    public function getCacheDir(): string
    {
        return $this->root . '/cache';
    }

    public function getLogDir(): string
    {
        return $this->root . '/logs';
    }

    protected function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(
            new class implements CompilerPassInterface {
                public function process(ContainerBuilder $container): void
                {
                    $publications = $container->findDefinition('calendify.core.orchestration.publications');
                    $memberships = $container->findDefinition(
                        'calendify.core.module.publishing.membership.memberships',
                    );
                    $container->setParameter('synthetic.quota_arguments', $container->resolveEnvPlaceholders([
                        'collections' => $publications->getArgument('$maxCollectionsPerPublisher'),
                        'publication_members' => $publications->getArgument('$maxMembers'),
                        'membership_members' => $memberships->getArgument('$maxMembers'),
                    ], true));
                }
            },
        );
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $policyFile = $this->getProjectDir() . '/config/packages/calendify_core.yaml';
        if (is_file($policyFile)) {
            $container->import($policyFile);
        }
        $container->extension('framework', ['secret' => 'synthetic-policy-kernel', 'http_method_override' => false]);
        $accounts = [
            'enabled' => $this->accounts,
            'limits' => ['api-address' => '%env(int:CALENDIFY_SYNTHETIC_POLICY_RATE)%'],
        ];
        if ($this->accounts) {
            $accounts += [
                'identity_changes' => $this->interactiveAccountFeatures,
                'registration' => ['enabled' => $this->interactiveAccountFeatures],
            ];
            if ($this->interactiveAccountFeatures) {
                $container
                    ->services()->set(RecordingConfirmations::class)->arg(
                        '$connection',
                        \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.connection'),
                    );
                $container->services()->alias(ConfirmationDelivery::class, RecordingConfirmations::class);
                $container
                    ->services()->set(PublicationFormatter::class)->factory([self::class, 'formatter'])
                    ->autoconfigure();
            }
            $accounts += [
                'security_directory' => '%env(CALENDIFY_SYNTHETIC_POLICY_ABSENT_STORAGE)%',
                'dummy_hash' => '%env(CALENDIFY_SYNTHETIC_POLICY_ABSENT_HASH)%',
                'limiter_key' => '%env(CALENDIFY_SYNTHETIC_POLICY_ABSENT_LIMITER)%',
                'social' => [
                    'enabled' => true,
                    'providers' => [
                        'configured-google' => [
                            'type' => 'google',
                            'client_id' => '%env(CALENDIFY_SYNTHETIC_POLICY_ABSENT_CLIENT)%',
                            'client_secret' => '%env(CALENDIFY_SYNTHETIC_POLICY_ABSENT_SECRET)%',
                            'redirect_uri' => '%env(CALENDIFY_SYNTHETIC_POLICY_ABSENT_CALLBACK)%',
                        ],
                    ],
                ],
            ];
            // Keep real security/provider services in the compiled container, without instantiating them.
            // Symfony correctly rejects entirely unused environment placeholders in disabled feature configuration.
            $container
                ->services()->alias('synthetic.unrequested_native_sessions', NativeSessionsInterface::class)->public();
        }
        $container->extension('calendify_core', [
            'database_url' => '%env(CALENDIFY_SYNTHETIC_POLICY_ABSENT_DSN)%',
            'quotas' => [
                'max_collections_per_publisher' => '%env(int:CALENDIFY_SYNTHETIC_POLICY_RATE)%',
                'max_members_per_collection' => 23,
            ],
            'calendar_reader' => ['enabled' => true, 'cursor_key' => 'synthetic-metadata-policy-cursor-key'],
            'exports' => ['enabled' => $this->interactiveAccountFeatures],
            'discovery_sections' => [
                [
                    'key' => 'configured',
                    'provider' => 'recent',
                    'titles' => ['en' => '%env(CALENDIFY_SYNTHETIC_POLICY_ABSENT_TITLE)%'],
                    'filters' => ['text' => '%env(CALENDIFY_SYNTHETIC_POLICY_ABSENT_QUERY)%'],
                ],
            ],
            'foreground_notifications' => [
                'enabled' => true,
                'reminder_minutes' => 7,
                'system_messages' => ['configured' => ['en' => '%env(CALENDIFY_SYNTHETIC_POLICY_ABSENT_MESSAGE)%']],
            ],
            'retention' => ['audit_days' => 0, 'backup_days' => 30],
            'accounts' => $accounts,
        ]);
        $container->services()->alias('synthetic.unrequested_discovery', DiscoveryReaderInterface::class)->public();
        $container
            ->services()->alias('synthetic.unrequested_notifications', ForegroundNotificationsInterface::class)
            ->public();
        $container->services()->set(LoggerInterface::class, NullLogger::class);
        $container->services()->set(HostClockConsumer::class)->autowire()->public();
    }

    public function getProjectDir(): string
    {
        return $this->root . '/project';
    }
}
