<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\IdentityAccess\Dto\CaptchaAnswer;
use Calendify\Core\Api\IdentityAccess\Dto\RegistrationInput;
use Calendify\Core\Api\IdentityAccess\Value\Credential\CaptchaPurpose;
use Calendify\Core\Integration\Contract\IdentityAccess\CaptchaPresentation;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\CaptchaMedia;
use Calendify\Core\Module\Accounts\Authentication\Captcha;
use Calendify\Core\Module\Accounts\Configuration\CaptchaConfiguration;
use Calendify\Core\Module\Accounts\Persistence\FileCaptchaStore;
use Calendify\Core\Shared\Security\PrivateSecurityDirectory;
use Calendify\Core\Tests\Fixtures\Accounts\SecurityServices as SecurityFactory;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Shared\RecordingOperationLogger;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use DomainException;
use PHPUnit\Framework\TestCase;
use SensitiveParameter;

final class CaptchaWorkflowTest extends TestCase
{
    private RecordingOperationLogger $logs;
    private TestAccounts $accounts;
    private Connection $connection;
    private SecurityFactory $factory;
    private Captcha $captcha;
    private CaptchaPresentation $presentation;

    public function testConfiguredNativeRegistrationCannotCreateOrSendWithoutFreshProof(): void
    {
        $registration = $this->factory->registration(
            $this->accounts->hasher,
            $this->accounts->mail,
            captcha: $this->captcha,
        );
        $before = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM account');
        $input = new RegistrationInput('CaptchaUser', 'captcha@example.invalid', TestAccounts::PASSWORD);
        $this->refused(fn() => $registration->request($input, $this->accounts->address));
        self::assertSame($before, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM account'));
        self::assertSame([], $this->accounts->mail->messages);
        $proof = $this->proof(CaptchaPurpose::Registration);
        $registration->request(
            new RegistrationInput($input->username, $input->email, $input->password(), $proof),
            $this->accounts->address,
        );
        self::assertSame($before + 1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM account'));
        self::assertCount(1, $this->accounts->mail->messages);
        $this->refused(
            fn() => $registration->request(
                new RegistrationInput('ReplayUser', 'replay@example.invalid', TestAccounts::PASSWORD, $proof),
                $this->accounts->address,
            ),
        );
        self::assertSame($before + 1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM account'));
        self::assertCount(1, $this->accounts->mail->messages);
    }

    private function refused(callable $operation): void
    {
        try {
            $operation();
            self::fail('Expected required challenge.');
        } catch (DomainException $failure) {
            self::assertSame('captcha.invalid_or_expired', $failure->getMessage());
        }
    }

    private function proof(CaptchaPurpose $purpose): CaptchaAnswer
    {
        $challenge = $this->captcha->issue($purpose, $this->accounts->address);
        $values = get_object_vars($this->presentation);
        self::assertIsString($values['digits']);

        return new CaptchaAnswer($challenge->id, $values['digits']);
    }

    public function testConfiguredResetLogsRejectionWithoutIssuingMailOrChangingCredentials(): void
    {
        $owner = $this->accounts->active('Alice', 'alice@example.invalid');
        $before = $this->connection->fetchOne(
            'SELECT password_hash FROM account WHERE public_uuid=?',
            [$owner->id->bytes()],
        );
        $recovery = $this->factory->passwordRecovery(
            $this->accounts->hasher,
            $this->accounts->mail,
            captcha: $this->captcha,
        );
        $mailBefore = \count($this->accounts->mail->messages);
        $this->refused(fn() => $recovery->request('alice@example.invalid', $this->accounts->address));
        self::assertCount($mailBefore, $this->accounts->mail->messages);
        self::assertCount(1, $this->logs->matching('account.reset_request', 'invalid'));
        $proof = $this->proof(CaptchaPurpose::PasswordReset);
        $recovery->request('alice@example.invalid', $this->accounts->address, $proof);
        self::assertCount($mailBefore + 1, $this->accounts->mail->messages);
        self::assertSame('reset', $this->accounts->mail->messages[$mailBefore]->purpose);
        $this->refused(fn() => $recovery->request('alice@example.invalid', $this->accounts->address, $proof));
        self::assertCount($mailBefore + 1, $this->accounts->mail->messages);
        self::assertSame(
            $before,
            $this->connection->fetchOne('SELECT password_hash FROM account WHERE public_uuid=?', [$owner->id->bytes()]),
        );
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 with the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->logs = new RecordingOperationLogger();
        $this->connection = SyntheticDatabase::recreate(operationLogger: $this->logs);
        $this->accounts = new TestAccounts($this->connection);
        $key = str_repeat('synthetic-captcha-key-', 3);
        $this->factory = new SecurityFactory(
            $this->connection,
            $this->accounts->clock,
            $this->accounts->securityDirectory,
            $key,
        );
        $this->presentation = new class implements CaptchaPresentation {
            public string $digits = '';

            public function render(#[SensitiveParameter] string $digits, string $locale): CaptchaMedia
            {
                $this->digits = $digits;

                return new CaptchaMedia('invented-image');
            }
        };
        $this->captcha = new Captcha(
            new CaptchaConfiguration(true, true),
            new FileCaptchaStore(new PrivateSecurityDirectory($this->accounts->securityDirectory)),
            $this->presentation,
            $this->accounts->clock,
            $this->accounts->limits,
            $key,
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->close();
        }
    }
}
