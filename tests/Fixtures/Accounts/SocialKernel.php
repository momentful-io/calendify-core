<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Accounts;

use Calendify\Core\Api\IdentityAccess\SocialAuthenticationInterface;
use Calendify\Core\Api\IdentityAccess\SocialNativeSessionsInterface;
use Calendify\Core\CalendifyCoreBundle;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;

/** Optional Core/Symfony host with no UI and an intentionally unopened synthetic database. */
final class SocialKernel extends Kernel
{
    use MicroKernelTrait;

    /** @param array<string, mixed> $accountOverrides */
    public function __construct(
        private readonly string $root,
        private readonly bool $enabled,
        private readonly string $providerKey = 'stable-github',
        private readonly bool $configureProvider = true,
        private readonly ?string $apiRedirect = null,
        private readonly array $accountOverrides = [],
    ) {
        parent::__construct('test_social_' . substr(hash('sha256', $root), 0, 12), false);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new CalendifyCoreBundle();
    }

    public function getProjectDir(): string
    {
        return $this->root . '/project';
    }

    public function getCacheDir(): string
    {
        return $this->root . '/cache';
    }

    public function getLogDir(): string
    {
        return $this->root . '/logs';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['secret' => 'synthetic-social-composition', 'test' => true]);
        $providers = $this->enabled ? [
            $this->providerKey => [
                'type' => 'github',
                'client_id' => 'synthetic-client',
                'client_secret' => 'synthetic-secret',
                'redirect_uri' => 'https://calendify.example.invalid/social/callback',
            ],
        ] : [];
        if ($this->enabled && null !== $this->apiRedirect) {
            $providers[$this->providerKey]['api_redirect_uri'] = $this->apiRedirect;
        }
        $social = ['enabled' => $this->enabled];
        if ($this->configureProvider) {
            $social['providers'] = $providers;
        }
        $container->extension('calendify_core', [
            'database_url' => 'mysql://root@127.0.0.1:1/calendify_synthetic_unopened',
            'accounts' => array_replace_recursive([
                'enabled' => true,
                'security_directory' => $this->root . '/private-security',
                'limiter_key' => str_repeat('synthetic-key', 4),
                'limits' => ['login-address' => 17, 'social-start-address' => 9],
                'dummy_hash' => 'synthetic-unused-dummy',
                'social' => $social,
                'registration' => ['enabled' => false],
            ], $this->accountOverrides),
        ]);
        $services = $container->services();
        $services->set(LoggerInterface::class, NullLogger::class);
        $services->alias('synthetic.native', SocialNativeSessionsInterface::class)->public();
        $services->alias('synthetic.connection', 'calendify.core.connection')->public();
        if ($this->enabled) {
            $services->alias('synthetic.social', SocialAuthenticationInterface::class)->public();
            $services->alias('synthetic.api_social', 'calendify.core.social.api_authentication')->public();
        }
    }
}
