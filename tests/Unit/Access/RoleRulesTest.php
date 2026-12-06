<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Access;

use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Extension\Contract\Type\PublicationTypeProvider;
use Calendify\Core\Extension\Contract\Type\TypeDefinition;
use Calendify\Core\Module\Access\Configuration\RoleRules;
use Calendify\Core\Module\Accounts\Configuration\RoleConfigurationWarmer;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class RoleRulesTest extends TestCase
{
    public function testDefaultPolicyPreservesExistingActionsAndDoesNotElevateRegistration(): void
    {
        $rules = new RoleRules();
        self::assertSame([], $rules->defaultRoles());
        self::assertSame(['calendify.administrator'], $rules->granting('roles.manage'));
        self::assertSame([], $rules->granting('Roles.manage'));
        self::assertSame([], $rules->permissions('example.unknown'));
    }

    public function testRevisionChangesWithPermissionsAndIsStableAcrossOrderAndDuplicates(): void
    {
        $roles = RoleRules::builtins();
        $a = new RoleRules($roles + ['example.editor' => ['event.manage', 'event.link.edit']]);
        $b = new RoleRules($roles + ['example.editor' => ['event.link.edit', 'event.manage', 'event.manage']]);
        $c = new RoleRules($roles + ['example.editor' => ['event.link.edit']]);
        self::assertSame($a->version('example.editor'), $b->version('example.editor'));
        self::assertNotSame($a->version('example.editor'), $c->version('example.editor'));
        self::assertMatchesRegularExpression('/\A[1-9][0-9]{0,19}\z/', $a->version('example.editor'));
    }

    public function testUnknownPermissionsAreRejected(): void
    {
        $this->expectExceptionMessage('roles.unknown_permission');
        new RoleRules(RoleRules::builtins() + ['example.editor' => ['event.mange']]);
    }

    public function testUnknownDefaultRoleIsRejected(): void
    {
        $this->expectExceptionMessage('registration.unknown_default_role');
        new RoleRules(defaultRoles: ['example.unknown']);
    }

    public function testInstalledExtensionDescriptorActionsAreValidatedWithoutAReadOrOrmDependency(): void
    {
        $provider = $this->createStub(PublicationTypeProvider::class);
        $provider
            ->method('describe')->willReturn(
                new TypeDefinition(
                    'example.conference',
                    PublicationKind::Collection,
                    'urn:example:conference:1',
                    'example.conference.create',
                    'example.conference.manage',
                    'example.conference.publish',
                    roomAction: 'example.conference.rooms',
                ),
            );
        $roles = RoleRules::builtins() + ['example.extension_editor' => ['example.conference.rooms']];
        $rules = RoleRules::forTypes($roles, ['example.extension_editor'], [$provider]);
        self::assertSame(['example.extension_editor'], $rules->granting('example.conference.rooms'));
        self::assertSame(['example.extension_editor'], $rules->defaultRoles());
    }

    public function testCacheWarmupInitializesLazyPolicyAndReportsInvalidConfiguration(): void
    {
        $rules = (new ReflectionClass(RoleRules::class))->newLazyGhost(static function (RoleRules $rules): void {
            $rules->__construct([]);
        });
        $warmer = new RoleConfigurationWarmer($rules);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('roles.administrator_required');
        $warmer->warmUp('/synthetic-unused-cache');
    }
}
