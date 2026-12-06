<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Shared;

use Calendify\Core\Api\CalendifyApi;
use Calendify\Core\Api\Host\AuditCorrelationInterface;
use Calendify\Core\Api\IdentityAccess\Value\Credential\CaptchaPurpose;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use Calendify\Core\Api\Publishing\CatalogueReaderInterface;
use Calendify\Core\Api\Publishing\DiscoveryReaderInterface;
use Calendify\Core\Module\Access\Configuration\RoleRules;
use Calendify\Core\Tests\Fixtures\Shared\LibraryKernel;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[Group('local-integration')]
final class LibraryFacadeTest extends TestCase
{
    /** @var list<string> */
    private array $roots = [];

    public function testDisabledOptionalCapabilitiesNeedNoDatabaseOrCredentialsToSelectTheApi(): void
    {
        $root = $this->root();
        $kernel = new LibraryKernel($root);
        try {
            $kernel->boot();
            $api = $kernel->getContainer()->get('synthetic.api');
            self::assertInstanceOf(CalendifyApi::class, $api);
            self::assertNull($api->catalogue);
            self::assertNull($api->discovery);
            self::assertNull($api->authentication->browserSessions);
            self::assertNull($api->authentication->registration);
            self::assertNull($api->media);
            self::assertNull($api->authentication->accountErasure);
            self::assertNotNull($api->operations->diagnostics);
            self::assertInstanceOf(
                AuditCorrelationInterface::class,
                $kernel
                    ->getContainer()->get('synthetic.correlation'),
            );
            self::assertNotNull($api->operations->imports);
            self::assertDirectoryDoesNotExist($root . '/private-security');
        } finally {
            $kernel->shutdown();
        }
    }

    private function root(): string
    {
        $root = sys_get_temp_dir() . '/calendify-library-kernel-' . bin2hex(random_bytes(8));
        $this->roots[] = $root;

        return $root;
    }

    public function testCatalogueAndDiscoveryAreTypedResourcesAndDirectInterfacesRemainAvailable(): void
    {
        $kernel = new LibraryKernel($this->root(), readers: true);
        try {
            $kernel->boot();
            $api = $kernel->getContainer()->get('synthetic.api');
            self::assertInstanceOf(CalendifyApi::class, $api);
            self::assertInstanceOf(CatalogueReaderInterface::class, $api->catalogue);
            self::assertInstanceOf(DiscoveryReaderInterface::class, $api->discovery);
            self::assertSame($api->catalogue, $kernel->getContainer()->get('synthetic.catalogue'));
        } finally {
            $kernel->shutdown();
        }
    }

    public function testConfiguredCaptchaUsesTheBundleWithoutUnrelatedDatabaseOrTokenCredentials(): void
    {
        $root = $this->root();
        $kernel = new LibraryKernel($root, configuration: [
            'accounts' => [
                'enabled' => true,
                'security_directory' => $root . '/private-security',
                'limiter_key' => str_repeat('synthetic-captcha-key', 3),
                'dummy_hash' => 'synthetic-unused-hash',
                'captcha' => ['registration' => true],
            ],
        ]);
        try {
            $kernel->boot();
            $api = $kernel->getContainer()->get('synthetic.api');
            self::assertInstanceOf(CalendifyApi::class, $api);
            self::assertNotNull($api->authentication->captcha);
            $purpose = CaptchaPurpose::Registration;
            self::assertTrue($api->authentication->captcha->required($purpose));
            $address = new ClientAddress('192.0.2.15');
            $challenge = $api->authentication->captcha->issue($purpose, $address);
            self::assertSame($purpose, $challenge->purpose);
            self::assertDirectoryExists($root . '/private-security');
        } finally {
            $kernel->shutdown();
        }
    }

    public function testSymfonyValidatesConfiguredPermissionsBeforeOpeningAnyDatabase(): void
    {
        $kernel = new LibraryKernel(
            $this->root(),
            configuration: ['access' => ['roles' => ['example.invalid' => ['event.mange']]]],
        );
        try {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('roles.unknown_permission');
            $kernel->boot();
            $kernel->getContainer()->get('synthetic.roles');
        } finally {
            $kernel->shutdown();
        }
    }

    public function testSymfonyRejectsUnknownDefaultRoleAndAcceptsValidatedInstalledActions(): void
    {
        $kernel = new LibraryKernel($this->root(), configuration: ['access' => ['default_roles' => ['example.unknown']]],
        );
        try {
            try {
                $kernel->boot();
                $kernel->getContainer()->get('synthetic.roles');
                self::fail('Unknown default role');
            } catch (InvalidArgumentException $e) {
                self::assertSame('registration.unknown_default_role', $e->getMessage());
            }
        } finally {
            $kernel->shutdown();
        }
        $kernel = new LibraryKernel($this->root(), configuration: [
            'access' => [
                'roles' => RoleRules::builtins() + ['example.rooms' => ['schedule.manage']],
                'default_roles' => ['example.rooms'],
            ],
        ]);
        try {
            $kernel->boot();
            $rules = $kernel->getContainer()->get('synthetic.roles');
            self::assertInstanceOf(RoleRules::class, $rules);
            self::assertSame(['schedule.manage'], $rules->permissions('example.rooms'));
            self::assertSame(['example.rooms'], $rules->defaultRoles());
        } finally {
            $kernel->shutdown();
        }
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->roots);
    }
}
