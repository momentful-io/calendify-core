<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\IdentityAccess\Dto\CaptchaAnswer;
use Calendify\Core\Api\IdentityAccess\Value\Credential\CaptchaPurpose;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use Calendify\Core\Integration\Contract\IdentityAccess\CaptchaPresentation;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\CaptchaMedia;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\CaptchaState;
use Calendify\Core\Module\Accounts\Authentication\Captcha;
use Calendify\Core\Module\Accounts\Authentication\LocalCaptchaPresentation;
use Calendify\Core\Module\Accounts\Configuration\CaptchaConfiguration;
use Calendify\Core\Module\Accounts\Persistence\FileCaptchaStore;
use Calendify\Core\Shared\Security\PrivateSecurityDirectory;
use Calendify\Core\Shared\Security\SecurityLimits;
use Calendify\Core\Tests\Fixtures\Accounts\CaptchaServices;
use Calendify\Core\Tests\Fixtures\Shared\ParallelWorkers;
use DomainException;
use FilesystemIterator;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\Clock\MockClock;

#[Group('local-integration')]
final class CaptchaTest extends TestCase
{
    private string $root;
    private MockClock $clock;
    private CaptchaPresentation $presentation;

    public function testBothPurposesDefaultOffAndDoNotCreateAChallengeDatabase(): void
    {
        $captcha = $this->service(new CaptchaConfiguration());
        self::assertFalse($captcha->required(CaptchaPurpose::Registration));
        self::assertFalse($captcha->required(CaptchaPurpose::PasswordReset));
        $captcha->verify(CaptchaPurpose::Registration, null, $this->address());
        self::assertFileDoesNotExist($this->root . '/captcha.sqlite');
        $this->refused(fn() => $captcha->issue(CaptchaPurpose::Registration, $this->address()), 'captcha.not_enabled');
    }

    private function service(?CaptchaConfiguration $configuration = null): Captcha
    {
        return new Captcha(
            $configuration ?? new CaptchaConfiguration(true, true),
            new FileCaptchaStore(new PrivateSecurityDirectory($this->root)),
            $this->presentation,
            $this->clock,
            new SecurityLimits($this->root, str_repeat('synthetic-captcha-key-', 3)),
            str_repeat('synthetic-captcha-key-', 3),
        );
    }

    private function address(): ClientAddress
    {
        return new ClientAddress('192.0.2.41');
    }

    private function refused(callable $operation, string $code = 'captcha.invalid_or_expired'): void
    {
        try {
            $operation();
            self::fail('Expected challenge refusal.');
        } catch (DomainException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testForeignPurposeAndRequesterCannotConsumeAValidOwnersProof(): void
    {
        $captcha = $this->service();
        $challenge = $captcha->issue(CaptchaPurpose::Registration, $this->address(), 'de-DE');
        self::assertSame(['id', 'purpose', 'expiresAt', 'locale'], array_keys(get_object_vars($challenge)));
        self::assertSame('de', $challenge->locale);
        $image = $captcha->media($challenge->id, $this->address());
        self::assertNotNull($image);
        self::assertSame('invented-image', $image['bytes']);
        self::assertSame('image/png', $image['type']);
        self::assertNull($captcha->media($challenge->id, new ClientAddress('192.0.2.42')));
        $answer = new CaptchaAnswer($challenge->id, $this->digits());
        $this->refused(fn() => $captcha->verify(CaptchaPurpose::PasswordReset, $answer, $this->address()));
        $this->refused(fn() => $captcha->verify(CaptchaPurpose::Registration, $answer, new ClientAddress('192.0.2.42')),
        );
        $captcha->verify(CaptchaPurpose::Registration, $answer, new ClientAddress('::ffff:192.0.2.41'));
        $this->refused(fn() => $captcha->verify(CaptchaPurpose::Registration, $answer, $this->address()));
        self::assertNull($captcha->media($challenge->id, $this->address()));
    }

    private function digits(): string
    {
        $values = get_object_vars($this->presentation);
        self::assertIsString($values['digits']);

        return $values['digits'];
    }

    public function testWrongAnswerConsumesOnlyItsOwnChallengeAndExpiryDoesNotAdmit(): void
    {
        $captcha = $this->service();
        $first = $captcha->issue(CaptchaPurpose::PasswordReset, $this->address());
        $correct = new CaptchaAnswer($first->id, $this->digits());
        $wrong = '000000' === $correct->answer ? '111111' : '000000';
        $this->refused(
            fn() => $captcha->verify(
                CaptchaPurpose::PasswordReset,
                new CaptchaAnswer($first->id, $wrong),
                $this->address(),
            ),
        );
        $this->refused(fn() => $captcha->verify(CaptchaPurpose::PasswordReset, $correct, $this->address()));
        $second = $captcha->issue(CaptchaPurpose::PasswordReset, $this->address());
        $answer = new CaptchaAnswer($second->id, $this->digits());
        $this->clock->sleep(301);
        self::assertNull($captcha->media($second->id, $this->address()));
        $this->refused(fn() => $captcha->verify(CaptchaPurpose::PasswordReset, $answer, $this->address()));
        $this->refused(fn() => $captcha->verify(CaptchaPurpose::PasswordReset, null, $this->address()));
    }

    public function testRealProcessesConsumeTheProtectedProofAtMostOnce(): void
    {
        $directory = new PrivateSecurityDirectory($this->root);
        $key = hash('sha256', 'invented-parallel-proof');
        $requester = hash('sha256', 'invented-requester');
        $expected = hash('sha256', 'invented-proof-hash');
        $store = new FileCaptchaStore($directory);
        $store->put(
            $key,
            new CaptchaState('registration', 1300, $requester, $expected, new CaptchaMedia('image')),
            1000,
        );
        unset($store);
        $results = ParallelWorkers::run(array_fill(0, 6, static function () use ($directory, $key, $requester): string {
            return null === (new FileCaptchaStore($directory))->take($key, 'registration', $requester, 1100)
                ? 'consumed' : 'accepted';
        }));
        self::assertSame(1, \count(array_filter($results, static fn(string $value): bool => 'accepted' === $value)));
        self::assertSame(5, \count(array_filter($results, static fn(string $value): bool => 'consumed' === $value)));
        self::assertSame(0600, fileperms($this->root . '/captcha.sqlite') & 0777);
    }

    public function testStorageDoesNotFollowAnUnexpectedDatabaseSymlink(): void
    {
        $directory = new PrivateSecurityDirectory($this->root);
        file_put_contents($this->root . '/unrelated', 'invented-unrelated-marker');
        symlink($this->root . '/unrelated', $this->root . '/captcha.sqlite');
        $store = new FileCaptchaStore($directory);
        try {
            $store->peek(hash('sha256', 'anything'));
            self::fail('Expected rejected storage alias.');
        } catch (RuntimeException $failure) {
            self::assertSame('captcha.storage_unavailable', $failure->getMessage());
        }
        self::assertSame('invented-unrelated-marker', file_get_contents($this->root . '/unrelated'));
    }

    public function testAnUnrelatedVersionOneDatabaseIsRefusedWithoutChangingItsRows(): void
    {
        $directory = new PrivateSecurityDirectory($this->root);
        $path = $this->root . '/captcha.sqlite';
        $database = new PDO('sqlite:' . $path);
        chmod($path, 0600);
        $database->exec('PRAGMA user_version=1');
        $database->exec('CREATE TABLE unrelated(value TEXT)');
        $database->exec("INSERT INTO unrelated VALUES('invented marker')");
        $store = new FileCaptchaStore($directory);
        try {
            $store->peek(hash('sha256', 'unrelated'));
            self::fail('Expected different application refusal.');
        } catch (RuntimeException $failure) {
            self::assertSame('captcha.storage_invalid', $failure->getMessage());
        }
        $row = $database->query('SELECT value FROM unrelated');
        self::assertNotFalse($row);
        self::assertSame('invented marker', $row->fetchColumn());
    }

    public function testActualLocalImageHasBoundedPngFormatInBothLocales(): void
    {
        if (!\function_exists('imagecreatetruecolor')) {
            self::markTestSkipped('Optional local CAPTCHA image presentation needs GD.');
        }
        $renderer = new LocalCaptchaPresentation();
        foreach (['en', 'de'] as $locale) {
            $media = $renderer->render('018579', $locale);
            self::assertSame(['image'], array_keys(get_object_vars($media)));
            $dimensions = getimagesizefromstring($media->image);
            self::assertNotFalse($dimensions);
            self::assertSame([280, 88], [$dimensions[0], $dimensions[1]]);
            self::assertSame('image/png', $dimensions['mime']);
        }
    }

    public function testPublicNativeFactoryComposesRealPresentationAndProtectedStore(): void
    {
        if (!\function_exists('imagecreatetruecolor')) {
            self::markTestSkipped('Enabled local presentation needs GD.');
        }
        $captcha = CaptchaServices::create(
            $this->root,
            str_repeat('synthetic-native-key-', 3),
            $this->clock,
            new CaptchaConfiguration(true),
        );
        self::assertTrue($captcha->required(CaptchaPurpose::Registration));
        self::assertFalse($captcha->required(CaptchaPurpose::PasswordReset));
        $challenge = $captcha->issue(CaptchaPurpose::Registration, $this->address());
        $image = $captcha->media($challenge->id, $this->address());
        self::assertNotNull($image);
        self::assertSame('image/png', $image['type']);
        self::assertNotFalse(getimagesizefromstring($image['bytes']));
    }

    protected function setUp(): void
    {
        if (!\in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('Optional local CAPTCHA needs PDO SQLite.');
        }
        $this->root = sys_get_temp_dir() . '/calendify-captcha-unit-' . bin2hex(random_bytes(12));
        $this->clock = new MockClock('2026-11-01 12:00:00 UTC');
        $this->presentation = new class implements CaptchaPresentation {
            public string $digits = '';

            public function render(#[SensitiveParameter] string $digits, string $locale): CaptchaMedia
            {
                $this->digits = $digits;

                return new CaptchaMedia('invented-image');
            }
        };
    }

    protected function tearDown(): void
    {
        if (!isset($this->root) || !is_dir($this->root)) {
            return;
        }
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
