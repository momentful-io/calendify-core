<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Personal;

use Calendify\Core\Api\PersonalUse\Configuration\StreamProfile;
use PHPUnit\Framework\TestCase;

final class StreamProfileTest extends TestCase
{
    public function testUnrestrictedAndRestrictedProfilesAreExplicitDifferentContracts(): void
    {
        $all = new StreamProfile('unrestricted');
        self::assertTrue($all->content('example.other'));
        self::assertTrue($all->provider('example.future'));
        $profile = new StreamProfile(
            'restricted',
            ['calendify.event', 'calendify.session', 'example.entry'],
            ['example.programme'],
            ['calendify.fixed' => 'fixed', 'example.relative' => 'relative', 'example.repeating' => 'recurrence'],
            ['fixed', 'relative'],
        );
        self::assertTrue($profile->content('calendify.event'));
        self::assertTrue($profile->content('calendify.session'));
        self::assertTrue($profile->content('example.entry'));
        self::assertTrue($profile->collection('example.programme'));
        self::assertTrue($profile->provider('example.relative'));
        self::assertFalse($profile->provider('example.repeating'));
        self::assertFalse($profile->content('example.other'));
        self::assertSame(['fixed', 'relative'], $profile->describe()['included_capabilities']);
    }

    public function testUndeclaredProviderFailsRatherThanSilentlyBecomingAnExcludedCase(): void
    {
        $this->expectExceptionMessage('stream.unclassified_provider');
        (new StreamProfile('restricted', providers: ['calendify.fixed' => 'fixed'], capabilities: ['fixed']))
            ->provider('example.unavailable');
    }

    public function testConfigurationOrderDoesNotChangeItsCursorDescription(): void
    {
        $one = new StreamProfile(
            'same',
            ['example.b', 'example.a'],
            ['example.y', 'example.x'],
            ['example.relative' => 'relative', 'calendify.fixed' => 'fixed'],
            ['relative', 'fixed'],
        );
        $two = new StreamProfile(
            'same',
            ['example.a', 'example.b'],
            ['example.x', 'example.y'],
            ['calendify.fixed' => 'fixed', 'example.relative' => 'relative'],
            ['fixed', 'relative'],
        );
        self::assertSame($one->describe(), $two->describe());
    }

    public function testCapabilityRestrictionRequiresAnExplicitProviderClassification(): void
    {
        $this->expectExceptionMessage('stream.provider_classification_required');
        new StreamProfile('incomplete', capabilities: ['fixed']);
    }

    public function testBuiltinFixedProviderCannotBeMisclassifiedToBypassGeneralValidation(): void
    {
        $this->expectExceptionMessage('stream.invalid_profile');
        new StreamProfile('invalid', providers: ['calendify.fixed' => 'recurrence']);
    }
}
