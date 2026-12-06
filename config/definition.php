<?php

declare(strict_types=1);
use Calendify\Core\Api\Publishing\Configuration\DiscoverySection;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Definition\RecurrenceRule;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Module\Access\Configuration\RoleRules;
use Calendify\Core\Shared\DependencyInjection\ApiWiring;
use Calendify\Core\Shared\Security\RateLimitPolicy;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;

return static function (DefinitionConfigurator $definition): void {
    $accountConfiguration = static function (NodeBuilder $root): void {
        $accounts = $root->arrayNode('accounts')->canBeEnabled()->children();
        foreach (['security_directory', 'limiter_key', 'dummy_hash'] as $name) {
            $accounts->scalarNode($name)->defaultValue('')->end();
        }
        $accounts->integerNode('session_lifetime')->defaultValue(43200)->min(60)->max(2592000)->end();
        $accounts->arrayNode('limits')->normalizeKeys(\false)->useAttributeAsKey('name')->integerPrototype()->min(1)->max(10000000)->end()->validate()->ifTrue(static fn(array $values): bool => [] !== \array_diff_key($values, (new RateLimitPolicy())->entries()))->thenInvalid('Unknown rate-limit key for the enabled account/API capability [security.invalid_limit].')->end()->end();
        $registration = $accounts->arrayNode('registration')->canBeEnabled()->children();
        $registration->booleanNode('accept_requests')->defaultTrue()->end();
        foreach (['allowed_email_hosts', 'blocked_email_hosts', 'blocked_username_fragments', 'blocked_passwords'] as $name) {
            $registration->arrayNode($name)->scalarPrototype()->cannotBeEmpty()->end()->end();
        }
        $registration->arrayNode('context_words')->defaultValue(['calendify', 'momentful'])->scalarPrototype()->cannotBeEmpty()->end()->end();
        $registration->end()->end();
        $captcha = $accounts->arrayNode('captcha')->addDefaultsIfNotSet()->children();
        $captcha->booleanNode('registration')->defaultFalse()->end();
        $captcha->booleanNode('password_reset')->defaultFalse()->end();
        $captcha->integerNode('lifetime_seconds')->defaultValue(300)->min(30)->max(900)->end();
        $captcha->end()->end();
        $social = $accounts->arrayNode('social')->canBeEnabled()->children();
        $social->integerNode('lifetime_seconds')->defaultValue(300)->min(30)->max(900)->end();
        $signup = $social->arrayNode('signup')->canBeEnabled()->children();
        $signup->enumNode('email_policy')->values(['defer', 'require_verified'])->defaultValue('defer')->end();
        $signup->end()->end();
        $providers = $social->arrayNode('providers')->normalizeKeys(\false)->useAttributeAsKey('key')->arrayPrototype()->children();
        $providers->enumNode('type')->values(['google', 'facebook', 'github'])->isRequired()->end();
        foreach (['client_id', 'client_secret', 'redirect_uri'] as $name) {
            $providers->scalarNode($name)->isRequired()->cannotBeEmpty()->end();
        }
        $providers->scalarNode('graph_version')->defaultNull()->end();
        $providers->scalarNode('api_redirect_uri')->defaultNull()->end();
        $providers->booleanNode('request_email')->defaultFalse()->end();
        $providers->enumNode('signup_email_policy')->values(['defer', 'require_verified', \null])->defaultNull()->end();
        $providers->end()->end()->end();
        $social->end()->end();
        $accounts->booleanNode('password_recovery')->defaultFalse()->end();
        $accounts->booleanNode('identity_changes')->defaultFalse()->end();
        $accounts->end()->end();
    };
    $root = $definition->rootNode()->children();
    $root->scalarNode('default_locale')->cannotBeEmpty()->defaultValue('en')->end();
    $serving = $root->arrayNode('serving_admission')->addDefaultsIfNotSet()->children();
    $serving->booleanNode('enabled')->defaultTrue()->end();
    $serving->arrayNode('route_prefixes')->scalarPrototype()->cannotBeEmpty()->end()->defaultValue(['calendify_'])->end();
    $serving->end()->end();
    $root->enumNode('visibility_inheritance_scope')->values(['same_publisher', 'authorized_both'])->defaultValue('same_publisher')->end();
    $quotas = $root->arrayNode('quotas')->addDefaultsIfNotSet()->children();
    $quotas->integerNode('max_collections_per_publisher')->min(1)->defaultValue(1000)->end();
    $quotas->integerNode('max_members_per_collection')->min(1)->defaultValue(100000)->end();
    $quotas->end()->end();
    $capabilities = $root->arrayNode('capabilities')->addDefaultsIfNotSet()->children();
    foreach (['directory', 'global_collection_creation', 'global_collection_management', 'independent_content_creation', 'programme_starts', 'global_subscriptions', 'registration', 'social_login', 'search'] as $capability) {
        $capabilities->booleanNode($capability)->defaultTrue()->end();
    }
    $recurrence = $root->arrayNode('recurrence')->addDefaultsIfNotSet()->children();
    $recurrence->arrayNode('frequencies')->defaultValue(RecurrenceRule::FREQUENCIES)->scalarPrototype()->end()->end();
    $recurrence->arrayNode('by_type')->normalizeKeys(\false)->useAttributeAsKey('type')->arrayPrototype()->scalarPrototype()->end()->end()->defaultValue([])->end();
    $recurrence->end()->end();
    $root->arrayNode('discovery_sections')->normalizeKeys(\false)->variablePrototype()->end()->defaultValue(DiscoverySection::defaults())->end();
    $notifications = $root->arrayNode('foreground_notifications')->canBeEnabled()->children();
    $notifications->integerNode('reminder_minutes')->min(1)->max(1440)->defaultValue(10)->end();
    $notifications->arrayNode('system_messages')->normalizeKeys(\false)->useAttributeAsKey('key')->arrayPrototype()->normalizeKeys(\false)->useAttributeAsKey('locale')->scalarPrototype()->end()->end()->defaultValue([])->end();
    $notifications->end()->end();
    $root->integerNode('catalogue_total_cap')->min(1)->max(1000000)->defaultValue(1000)->end();
    $root->integerNode('import_max_rows')->min(1)->max(100000)->defaultValue(50000)->end();
    $root->scalarNode('database_url')->defaultValue('%env(CALENDIFY_DATABASE_URL)%')->cannotBeEmpty()->info('Database URL; by default read from the environment variable CALENDIFY_DATABASE_URL.')->end();
    $root->integerNode('database_statement_timeout_ms')->min(0)->max(600000)->defaultValue(5000)->info('One native timeout per physical connection; 0 disables it. Operational safety only, not a response-time target.')->end();
    $root->enumNode('classification_cache')->values(['disabled', 'on_write', 'rebuild_only'])->defaultValue('on_write')->end();
    $readPolicy = $root->arrayNode('read_policy')->addDefaultsIfNotSet()->children();
    $readPolicy->enumNode('freshness')->values(['controlled_writes', 'verify_on_read'])->defaultValue('controlled_writes')->end();
    $readPolicy->enumNode('pagination')->values(['live_keyset', 'strict_restart'])->defaultValue('live_keyset')->end();
    $readPolicy->variableNode('checks')->defaultNull()->validate()->ifTrue(static fn(mixed $value): bool => \null !== $value && (!\is_array($value) || !\array_is_list($value) || \array_filter($value, \is_string(...)) !== $value))->thenInvalid('Read checks must be a list of source/derived check names [freshness.invalid_checks].')->end()->end();
    $readPolicy->end()->end();
    $clients = $root->arrayNode('client_credentials')->canBeEnabled()->children();
    $clients->integerNode('maximum_lifetime_seconds')->min(1)->end();
    $clients->end()->validate()->ifTrue(static fn(array $value): bool => $value['enabled'] && !isset($value['maximum_lifetime_seconds']))->thenInvalid('Enabling client credentials requires maximum_lifetime_seconds [credential.explicit_lifetime_policy_required].')->end()->end();
    $logs = $root->arrayNode('operation_log')->addDefaultsIfNotSet()->children();
    $logs->scalarNode('directory')->defaultValue('%kernel.logs_dir%/calendify')->cannotBeEmpty()->end();
    $logs->end()->end();
    $retention = $root->arrayNode('retention')->addDefaultsIfNotSet()->children();
    $retention->integerNode('audit_days')->defaultValue(30)->min(0)->max(3650)->end();
    $retention->integerNode('backup_days')->defaultValue(30)->min(0)->max(3650)->end();
    $retention->end()->end();
    $erasure = $root->arrayNode('erasure')->canBeEnabled()->children();
    $erasure->scalarNode('directory')->defaultValue('')->end();
    $erasure->integerNode('cleanup_limit')->defaultValue(100)->min(1)->max(1000)->end();
    $erasure->end()->end();
    $media = $root->arrayNode('media')->canBeEnabled()->children();
    $media->scalarNode('original_directory')->defaultValue('')->end();
    $media->arrayNode('excluded_directories')->scalarPrototype()->end()->defaultValue([])->end();
    foreach (['max_original_bytes' => [10485760, 1024, 52428800], 'max_pixels' => [12000000, 1, 24000000], 'avatar_size' => [256, 32, 1024], 'max_assets_per_account' => [1000, 1, 100000], 'max_text_locales' => [64, 1, 512]] as $name => [$default, $minimum, $maximum]) {
        $media->integerNode($name)->defaultValue($default)->min($minimum)->max($maximum)->end();
    }
    $media->end()->end();
    $access = $root->arrayNode('access')->addDefaultsIfNotSet()->children();
    $access->arrayNode('roles')->normalizeKeys(\false)->useAttributeAsKey('key')->arrayPrototype()->scalarPrototype()->end()->end()->defaultValue(RoleRules::builtins())->end();
    $access->arrayNode('default_roles')->scalarPrototype()->end()->defaultValue([])->end();
    $access->end()->end();
    $root->booleanNode('provider_role_requests_enabled')->defaultTrue()->end();
    $root->integerNode('provider_role_requests_daily_maximum')->defaultValue(3)->min(1)->max(100)->end();
    $readLimits = $root->arrayNode('read_limits')->addDefaultsIfNotSet()->children();
    $readLimits->integerNode('max_window_days')->defaultValue(ReadWindow::DEFAULT_MAX_DAYS)->min(1)->max(ReadWindow::MAX_DAYS)->end();
    $readLimits->integerNode('default_window_days')->defaultValue(OccurrenceQuery::DEFAULT_DAYS)->min(1)->max(ReadWindow::MAX_DAYS)->end();
    $readLimits->end()->end();
    $reader = $root->arrayNode('calendar_reader')->canBeEnabled()->children();
    $reader->scalarNode('cursor_key')->defaultValue('')->end();
    $reader->end()->end();
    $exports = $root->arrayNode('exports')->canBeEnabled()->children();
    $exports->variableNode('limits')->defaultValue([])->validate()->ifTrue(static fn(mixed $value): bool => !\is_array($value))->thenInvalid('Export limits must map format and type keys to positive integers or null.')->end()->end();
    $exports->integerNode('ics_past_weeks')->defaultValue(4)->min(0)->end();
    $exports->integerNode('ics_future_months')->defaultValue(12)->min(0)->end();
    $exports->integerNode('feed_past_months')->defaultValue(2)->min(1)->end();
    $exports->variableNode('feed_items')->defaultValue(200)->validate()->ifTrue(static fn(mixed $value): bool => \null !== $value && (!\is_int($value) || $value < 1))->thenInvalid('Feed item limit must be a positive integer or null.')->end()->end();
    $exports->variableNode('additional_format_items')->defaultValue(1000)->validate()->ifTrue(static fn(mixed $value): bool => \null !== $value && (!\is_int($value) || $value < 1))->thenInvalid('Additional format item limit must be a positive integer or null.')->end()->end();
    $exports->end()->end();
    $personalReader = $root->arrayNode('personal_stream_reader')->canBeEnabled()->children();
    $personalReader->scalarNode('cursor_key')->defaultValue('')->end();
    $personalReader->end()->end();
    ApiWiring::configure($root);
    $accountConfiguration($root);
    $root->end();
};
