<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Operations;

use Calendify\Core\Api\Host\Configuration\CoreCapabilities;
use Calendify\Core\Api\IdentityAccess\Value\Social\SocialEmailPolicy;
use Calendify\Core\Api\Operations\Configuration\RetentionPolicy;
use Calendify\Core\Api\Operations\SystemConfigurationInterface;
use Calendify\Core\Api\Publishing\Configuration\DiscoverySection;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Temporal\Configuration\ReadLimits;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Value\Definition\RecurrenceRule;
use Calendify\Core\Api\Temporal\Value\Preparation\ClassificationCacheMode;
use Calendify\Core\Module\Accounts\Configuration\SocialSignupConfiguration;
use Calendify\Core\Module\Operations\Configuration\ApiPolicy;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Security\RateLimitPolicy;
use SensitiveParameter;

/** Only a fixed allowlist is retained from trusted normalized installation configuration.
 * @phpstan-type SocialConfig array{enabled:bool,lifetime_seconds:int,signup:array{enabled:bool,email_policy:string},providers:array<string,array{type:string,request_email:bool,signup_email_policy:?string,api_redirect_uri:?string}>}
 * @phpstan-type AccountsConfig array{enabled:bool,session_lifetime:int,registration:array{enabled:bool,accept_requests:bool},password_recovery:bool,identity_changes:bool,captcha:array{registration:bool,password_reset:bool,lifetime_seconds:int},social:SocialConfig,limits?:array<string,int>}
 * @phpstan-type CoreConfig array{default_locale?:string,classification_cache?:string,read_limits?:array{max_window_days:int,default_window_days:int},read_policy?:array{freshness:string,pagination:string,checks:?list<string>},quotas:array{max_collections_per_publisher:int,max_members_per_collection:int},client_credentials?:array{enabled:bool,maximum_lifetime_seconds?:int},retention:array{audit_days:int,backup_days:int},visibility_inheritance_scope:string,calendar_reader:array{enabled:bool},personal_stream_reader:array{enabled:bool},media:array{enabled:bool},erasure:array{enabled:bool},provider_role_requests_enabled:bool,accounts:AccountsConfig}
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") This operator projection describes the supplied feature policies.
 *
 * @internal
 */
final readonly class SystemConfiguration implements SystemConfigurationInterface
{
    /** @var array<string,mixed> */
    private array $policy;

    /** @param array<string,mixed> $core Trusted normalized Core configuration; never request data. */
    public function __construct(
        #[SensitiveParameter] array $core,
        ?ApiPolicy $apiPolicy = null,
        private CoreCapabilities $capabilities = new CoreCapabilities(),
        ReadLimits $readLimits = new ReadLimits(),
    ) {
        /** @var CoreConfig $core */
        $retention = new RetentionPolicy($core['retention']['audit_days'], $core['retention']['backup_days']);
        $accounts = $core['accounts'];
        $defaultLocale = $core['default_locale'] ?? 'en';
        new CatalogueQuery(locale: $defaultLocale);
        $this->policy = [
            'schema' => 'calendify.installation-policy/1',
            'default_locale' => $defaultLocale,
            'classification_cache' => ClassificationCacheMode::from(
                $core['classification_cache'] ?? 'on_write',
            )->value,
            'read_policy' => ReadPolicy::fromConfiguration(
                $core['read_policy'] ?? [
                    'freshness' => 'controlled_writes',
                    'pagination' => 'live_keyset',
                    'checks' => null,
                ],
            )->describe(),
            'capabilities' => get_object_vars($this->capabilities),
            'read_limits' => [
                'max_window_days' => $readLimits->maxWindowDays,
                'default_window_days' => $readLimits->defaultWindowDays,
            ],
            'quotas' => [
                'max_collections_per_publisher' => $core['quotas']['max_collections_per_publisher'],
                'max_members_per_collection' => $core['quotas']['max_members_per_collection'],
            ],
            'client_credentials' => array_intersect_key(
                $core['client_credentials'] ?? ['enabled' => false],
                array_flip(['enabled', 'maximum_lifetime_seconds']),
            ),
            'retention' => ['audit_days' => $retention->auditDays, 'backup_days' => $retention->backupDays],
            'core' => [
                'visibility_inheritance_scope' => $core['visibility_inheritance_scope'],
                'calendar_reader' => $core['calendar_reader']['enabled'],
                'personal_stream_reader' => $core['personal_stream_reader']['enabled'],
                'media' => $core['media']['enabled'],
                'erasure' => $core['erasure']['enabled'],
                'provider_role_requests' => $core['provider_role_requests_enabled'],
            ],
            'accounts' => $this->accounts($accounts),
            'api' => null === $apiPolicy
                ? null
                : [
                    'enabled' => $apiPolicy->enabled,
                    'human_sessions' => $apiPolicy->enabled && $apiPolicy->humanSessions,
                    'rates' => $apiPolicy->rates->entries(),
                ],
        ] + $this->features($core);
    }

    /** @param AccountsConfig $config
     * @return array<string,mixed>
     */
    private function accounts(#[SensitiveParameter] array $config): array
    {
        $enabled = $config['enabled'];

        return [
            'enabled' => $enabled,
            'session_lifetime_seconds' => $config['session_lifetime'],
            'registration' => $enabled && $this->capabilities->registration && $config['registration']['enabled']
                && $config['registration']['accept_requests'],
            'password_recovery' => $enabled && $config['password_recovery'],
            'identity_changes' => $enabled && $config['identity_changes'],
            'captcha' => [
                'registration' => $config['captcha']['registration'],
                'password_reset' => $config['captcha']['password_reset'],
                'lifetime_seconds' => $config['captcha']['lifetime_seconds'],
            ],
            'social' => $this->social(
                $config['social'],
                $enabled && $this->capabilities->socialLogin,
                $this->capabilities->registration && $config['registration']['enabled']
                && $config['registration']['accept_requests'],
            ),
            'rates' => (new RateLimitPolicy($config['limits'] ?? []))->entries(),
        ];
    }

    /** @param SocialConfig $config
     * @return array<string,mixed>
     */
    private function social(#[SensitiveParameter] array $config, bool $accountsEnabled, bool $registration): array
    {
        $policies = [];
        foreach ($config['providers'] as $key => $provider) {
            if (null !== $provider['signup_email_policy']) {
                $policies[$key] = SocialEmailPolicy::from($provider['signup_email_policy']);
            }
        }
        $signup = new SocialSignupConfiguration(
            $config['signup']['enabled'],
            SocialEmailPolicy::from($config['signup']['email_policy']),
            $policies,
        );
        $providers = [];
        foreach ($config['providers'] as $key => $provider) {
            $providers[$key] = [
                'type' => $provider['type'],
                'request_email' => $provider['request_email'],
                'signup_email_policy' => $signup->emailPolicyFor($key)->value,
                'api_callback_configured' => null !== $provider['api_redirect_uri'],
            ];
        }
        ksort($providers);

        return [
            'enabled' => $accountsEnabled && $config['enabled'],
            'signup_enabled' => $accountsEnabled && $config['enabled'] && $signup->enabled && $registration,
            'signup_email_policy' => $signup->emailPolicy->value,
            'lifetime_seconds' => $config['lifetime_seconds'],
            'providers' => $providers,
        ];
    }

    /** @param array<string,mixed> $core Trusted normalized configuration or its safe DI projection
     * @return array<string,mixed>
     */
    private function features(#[SensitiveParameter] array $core): array
    {
        /** @var array{frequencies:list<string>,by_type:array<string,list<string>>} $recurrence */
        $recurrence = $core['recurrence'] ?? ['frequencies' => RecurrenceRule::FREQUENCIES, 'by_type' => []];
        TypeRegistry::validateRecurrenceConfiguration($recurrence['frequencies'], $recurrence['by_type']);
        $sections = [];
        foreach ($core['discovery_sections'] ?? DiscoverySection::defaults() as $section) {
            // Validate only descriptor metadata; private text/filter values need not resolve for this operation.
            $descriptor = new DiscoverySection($section['key'], $section['provider'], ['en' => 'Configured section'],
                $section['enabled'] ?? true, $section['page_size'] ?? 20);
            $sections[] = [
                'key' => $descriptor->key,
                'provider' => $descriptor->providerKey,
                'enabled' => $descriptor->enabled,
                'page_size' => $descriptor->pageSize,
                'filter_count' => $section['filter_count'] ?? count($section['filters'] ?? []),
            ];
        }
        $notifications = $core['foreground_notifications'] ?? ['enabled' => false, 'reminder_minutes' => 10];

        /** @var array{enabled:bool} $exports */
        $exports = $core['exports'] ?? ['enabled' => false];

        return [
            'exports' => ['enabled' => $exports['enabled']],
            'recurrence' => $recurrence,
            'discovery_sections' => $sections,
            'foreground_notifications' => [
                'enabled' => $notifications['enabled'],
                'reminder_minutes' => $notifications['reminder_minutes'],
                'system_message_count' => $notifications['system_message_count'] ?? count(
                    $notifications['system_messages'] ?? [],
                ),
            ],
        ];
    }

    public function inspect(): array
    {
        return $this->policy;
    }
}
