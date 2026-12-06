<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\IdentityAccess\SocialAuthenticationInterface;
use Calendify\Core\Api\IdentityAccess\SocialNativeSessionsInterface;
use Calendify\Core\Tests\Fixtures\Accounts\SocialKernel;
use Doctrine\DBAL\Connection;
use FilesystemIterator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

#[Group('local-integration')]
final class SocialCompositionTest extends TestCase
{
    private string $root;
    private ?SocialKernel $kernel = null;

    /** @return iterable<string, array{array<string,mixed>, bool, string, bool}> */
    public static function signupPolicies(): iterable
    {
        yield 'default defer' => [['social' => ['signup' => ['enabled' => true]]], true, 'defer', false];
        yield 'global strict' => [
            ['social' => ['signup' => ['enabled' => true, 'email_policy' => 'require_verified']]],
            true,
            'require_verified',
            false,
        ];
        yield 'literal persistent key override' => [
            [
                'social' => [
                    'signup' => [
                        'enabled' => true,
                        'email_policy' => 'require_verified',
                    ],
                    'providers' => ['stable-github' => ['signup_email_policy' => 'defer', 'request_email' => true]],
                ],
            ],
            true,
            'defer',
            false,
        ];
        yield 'master registration closed' => [
            [
                'social' => ['signup' => ['enabled' => true]],
                'registration' => ['accept_requests' => false],
            ],
            false,
            'defer',
            false,
        ];
        yield 'configured CAPTCHA' => [
            [
                'social' => ['signup' => ['enabled' => true]],
                'captcha' => ['registration' => true],
            ],
            true,
            'defer',
            true,
        ];
        yield 'domain restriction cannot be omitted' => [
            [
                'social' => ['signup' => ['enabled' => true]],
                'registration' => ['allowed_email_hosts' => ['example.invalid']],
            ],
            true,
            'require_verified',
            false,
        ];
    }

    public function testEnabledCoreHostWithoutUiPreservesTheStableNamespaceWithoutOpeningSqlOrAProvider(): void
    {
        $this->kernel = new SocialKernel($this->root, true);
        $this->kernel->boot();
        $container = $this->kernel->getContainer();
        $social = $container->get('synthetic.social');
        self::assertInstanceOf(SocialAuthenticationInterface::class, $social);
        self::assertSame(['stable-github'], $social->configured());
        $api = $container->get('synthetic.api_social');
        self::assertInstanceOf(SocialAuthenticationInterface::class, $api);
        self::assertSame([], $api->providers());
        $native = $container->get('synthetic.native');
        self::assertInstanceOf(SocialNativeSessionsInterface::class, $native);
        self::assertCount(1, $native->socialProviders());
        self::assertSame(
            [
                'key' => 'stable-github',
                'type' => 'github',
                'signupEnabled' => false,
                'signupEmailPolicy' => 'defer',
                'signupCaptchaRequired' => false,
            ],
            get_object_vars($native->socialProviders()[0]),
        );
        $connection = $container->get('synthetic.connection');
        self::assertInstanceOf(Connection::class, $connection);
        self::assertFalse($connection->isConnected());
    }

    public function testDisabledSocialDoesNotNeedProviderCredentialsOrBrowserState(): void
    {
        $this->kernel = new SocialKernel($this->root, false);
        $this->kernel->boot();
        $container = $this->kernel->getContainer();
        self::assertFalse($container->has('synthetic.social'));
        $native = $container->get('synthetic.native');
        self::assertInstanceOf(SocialNativeSessionsInterface::class, $native);
        self::assertSame([], $native->socialProviders());
        $connection = $container->get('synthetic.connection');
        self::assertInstanceOf(Connection::class, $connection);
        self::assertFalse($connection->isConnected());
    }

    public function testApiCallbackUsesTheSameStableIdentityConfigurationWithoutOpeningSql(): void
    {
        $this->kernel = new SocialKernel(
            $this->root,
            true,
            apiRedirect: 'https://calendify.example.invalid/api/v1/social/stable-github/callback',
        );
        $this->kernel->boot();
        $container = $this->kernel->getContainer();
        $native = $container->get('synthetic.social');
        $api = $container->get('synthetic.api_social');
        self::assertInstanceOf(SocialAuthenticationInterface::class, $native);
        self::assertInstanceOf(SocialAuthenticationInterface::class, $api);
        self::assertNotSame($native, $api);
        self::assertSame(['stable-github'], $api->configured());
        self::assertEquals($native->providers(), $api->providers());
        $connection = $container->get('synthetic.connection');
        self::assertInstanceOf(Connection::class, $connection);
        self::assertFalse($connection->isConnected());
    }

    public function testEnabledWithoutConfiguredProvidersExposesNoControlOrUnopenedConnectionWarning(): void
    {
        $this->kernel = new SocialKernel($this->root, true, configureProvider: false);
        $this->kernel->boot();
        $social = $this->kernel->getContainer()->get('synthetic.social');
        self::assertInstanceOf(SocialAuthenticationInterface::class, $social);
        self::assertSame([], $social->providers());
        $connection = $this->kernel->getContainer()->get('synthetic.connection');
        self::assertInstanceOf(Connection::class, $connection);
        self::assertFalse($connection->isConnected());
    }

    public function testInvalidPersistentNamespaceIsRejectedInsteadOfRenamingAnExistingIdentity(): void
    {
        $this->kernel = new SocialKernel($this->root, true, 'UppercaseKey');
        $this->kernel->boot();
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('social.invalid_configuration');
        $service = $this->kernel->getContainer()->get('synthetic.social');
        self::assertInstanceOf(SocialAuthenticationInterface::class, $service);
        $service->providers();
    }

    /** @param array<string, mixed> $overrides */
    #[DataProvider('signupPolicies')]
    public function testSignupPolicyMetadataComposesWithoutUiMailOrOpeningSql(
        array $overrides,
        bool $enabled,
        string $policy,
        bool $captcha,
    ): void {
        $this->kernel = new SocialKernel(
            $this->root,
            true,
            apiRedirect: 'https://calendify.example.invalid/api/v1/social/stable-github/callback',
            accountOverrides: $overrides,
        );
        $this->kernel->boot();
        $container = $this->kernel->getContainer();
        $native = $container->get('synthetic.social');
        $api = $container->get('synthetic.api_social');
        self::assertInstanceOf(SocialAuthenticationInterface::class, $native);
        self::assertInstanceOf(SocialAuthenticationInterface::class, $api);
        self::assertSame([
            'key' => 'stable-github',
            'type' => 'github',
            'signupEnabled' => $enabled,
            'signupEmailPolicy' => $policy,
            'signupCaptchaRequired' => $captcha,
        ], get_object_vars($native->providers()[0]));
        self::assertEquals($native->providers(), $api->providers());
        $connection = $container->get('synthetic.connection');
        self::assertInstanceOf(Connection::class, $connection);
        self::assertFalse($connection->isConnected());
    }

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/calendify-social-composition-' . bin2hex(random_bytes(10));
        mkdir($this->root . '/project', 0700, true);
    }

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
        foreach (
            new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            ) as $path
        ) {
            $path->isDir() && !$path->isLink() ? rmdir($path->getPathname()) : unlink($path->getPathname());
        }
        rmdir($this->root);
    }
}
