<?php

declare(strict_types=1);
use Calendify\Core\Api\Host\RequestLimitsInterface;
use Calendify\Core\Integration\Host\OperationalLogger;
use Calendify\Core\Shared\Http\ApiContext;
use Calendify\Core\Shared\Http\ApiErrors;
use Calendify\Core\Shared\Http\ApiRequest;
use Calendify\Core\Shared\Http\ApiResponse;
use Calendify\Core\Shared\Http\EntityTags;
use Calendify\Core\Shared\Http\HeadSerialization;
use Calendify\Core\Shared\Http\OpenApiFactory;
use Calendify\Core\Shared\Http\Problems;
use Calendify\Core\Shared\Http\Serializer\CoreXmlNormalizer;
use Calendify\Core\Shared\Http\WriteState;
use Calendify\Core\Shared\Security\SecurityLimits;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Log\Logger;

/** REST API transport: request and response handling, security limits, request context, OpenAPI and XML. */
return static function (ContainerConfigurator $container, array $config): void {
    $services = $container->services()->defaults()->private()->autowire()->autoconfigure();
    $services
        ->set('calendify.core.shared.http.headserialization', HeadSerialization::class)->args(
            [
                '$inner' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.shared.http.headserialization.inner',
                ),
            ],
        )->decorate('api_platform.state_processor.serialize');
    $services->set('calendify.core.shared.http.apierrors', ApiErrors::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext'), '$problems' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.problems')]);
    $services->set('calendify.core.shared.http.apirequest', ApiRequest::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')]);
    $services->set('calendify.core.shared.http.entitytags', EntityTags::class)->private()->autowire()->autoconfigure();
    $services->set('calendify.core.shared.http.problems', Problems::class)->private()->autowire()->autoconfigure();
    $services->set('calendify.core.shared.http.writestate', WriteState::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')]);
    $services->set('calendify.api.logger.sink', Logger::class)->args(['info']);
    $services
        ->set('calendify.api.logger', OperationalLogger::class)->args(
            ['$sink' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.api.logger.sink')],
        );
    $services
        ->set('calendify.core.shared.http.apiresponse', ApiResponse::class)->args(
            [
                '$logger' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.api.logger'),
                '$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.shared.http.apicontext',
                ),
            ],
        );
    $services
        ->set('calendify.core.shared.security.securitylimits', SecurityLimits::class)->args(
            [
                '$directory' => $config['security_directory'],
                '$key' => $config['limiter_key'],
                '$limits' => $config['limits'] ?? [],
                '$excludedDirectories' => ['%kernel.project_dir%', '%kernel.cache_dir%', '%kernel.logs_dir%'],
            ],
        )->lazy();
    $services->alias(RequestLimitsInterface::class, 'calendify.core.shared.security.securitylimits')->public();
    $services
        ->set('calendify.core.shared.http.apicontext', ApiContext::class)->args(
            [
                '$requests' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('request_stack'),
                '$tokens' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'security.token_storage',
                ),
                '$enabled' => $config['enabled'],
                '$urls' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('router'),
            ],
        );
    $services
        ->set('calendify.core.shared.http.openapifactory', OpenApiFactory::class)->args(
            [
                '$readLimits' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.api.temporal.configuration.readlimits',
                ),
                '$inner' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.shared.http.openapifactory.inner',
                ),
                '$prefix' => $config['prefix'],
                '$requests' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('request_stack'),
            ],
        )->decorate('api_platform.openapi.factory', invalidBehavior: ContainerInterface::IGNORE_ON_INVALID_REFERENCE);
    $services
        ->set('calendify.core.shared.http.serializer.corexmlnormalizer', CoreXmlNormalizer::class)->tag(
            'serializer.normalizer',
            ['priority' => 100],
        );
};
