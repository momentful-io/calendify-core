<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Accounts;

use Calendify\Core\Api\IdentityAccess\Dto\RegistrationInput;
use Calendify\Core\Module\Accounts\Registration\RegistrationPolicy;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RegistrationPolicyTest extends TestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function invalidInputs(): iterable
    {
        yield 'punctuation' => ['bad-name', 'reader@example.invalid', 'uncommon test phrase 99'];
        yield 'overlong handle' => [str_repeat('a', 65), 'reader@example.invalid', 'uncommon test phrase 99'];
        yield 'new nonascii handle' => ['Älice', 'reader@example.invalid', 'uncommon test phrase 99'];
        yield 'invalid email' => ['Reader', 'bad@', 'uncommon test phrase 99'];
        yield 'invalid local' => ['Reader', 'reader with space@example.invalid', 'uncommon test phrase 99'];
        yield 'common password' => ['Reader', 'reader@example.invalid', 'Password123'];
        yield 'short password' => ['Reader', 'reader@example.invalid', 'short'];
        yield 'binary password' => ['Reader', 'reader@example.invalid', "uncommon\0test phrase"];
        yield 'host policy' => ['Reader', 'reader@blocked.example', 'uncommon test phrase 99'];
        yield 'name policy' => ['MyAdminName', 'reader@example.invalid', 'uncommon test phrase 99'];
    }

    public function testNewHandlePolicyAndIdnaEmailKeysPreserveDisplayInput(): void
    {
        $input = new RegistrationInput(
            'InventedAlice', 'Reader@BÜCHER.example', 'a sufficiently uncommon test phrase 7',
        );
        self::assertSame(['username' => 'inventedalice', 'email' => 'reader@xn--bcher-kva.example'],
            (new RegistrationPolicy(['password123']))->validate($input));
        self::assertSame('Reader@BÜCHER.example', $input->email);
        self::assertSame(['sensitive' => true], $input->__debugInfo());
    }

    #[DataProvider('invalidInputs')]
    public function testInvalidOrBlockedInputsAreRejected(string $username, string $email, string $password): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new RegistrationPolicy(['password123'],
            blockedEmailHosts: ['blocked.example'],
            blockedUsernameFragments: ['admin']))
            ->validate(new RegistrationInput($username, $email, $password));
    }

    public function testDisabledRegistrationCannotProceed(): void
    {
        $this->expectException(DomainException::class);
        (new RegistrationPolicy(['password123'], enabled: false))->validate(
            new RegistrationInput('Reader', 'reader@example.invalid', 'uncommon test phrase 99'),
        );
    }
}
