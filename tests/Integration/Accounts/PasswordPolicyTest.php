<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Module\Accounts\Authentication\PasswordBlocklist;
use Calendify\Core\Module\Accounts\Authentication\PasswordPolicy;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory;

#[Group('local-integration')]
final class PasswordPolicyTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function predictablePasswords(): iterable
    {
        yield 'public breached word' => ['password123'];
        yield 'public corpus folded variant' => ['QWERTYUIOP'];
        yield 'numeric public corpus' => ['12345678'];
        yield 'product adorned' => ['Calendify2026!'];
        yield 'organization adorned' => ['Momentful!42'];
        yield 'configured host adorned' => ['Inventedhost2026!'];
        yield 'username adorned' => ['InventedReader2026!'];
        yield 'email local adorned' => ['InboxReader2026!'];
        yield 'full email' => ['InboxReader@example.invalid'];
    }

    /** @return iterable<string, array{string}> */
    public static function acceptedPasswords(): iterable
    {
        yield 'beyond bcrypt byte limit' => [str_repeat('a private invented phrase ', 4) . 'A'];
        yield '64 multibyte characters' => [str_repeat('界', 64)];
        yield 'emoji' => ['🦉🌙🚲🪴🍋🧶🦋🪁'];
        yield 'whitespace' => ['  invented phrase with spaces  '];
        yield '1024 byte boundary' => [str_repeat('界', 341) . '!'];
        yield 'combining marks unchanged' => [str_repeat("e\u{0301}", 16) . ' invented phrase'];
    }

    #[DataProvider('predictablePasswords')]
    public function testInstalledCorpusAndContextRejectPredictablePasswords(string $password): void
    {
        $policy = new PasswordPolicy([], ['calendify', 'momentful', 'inventedhost'], new PasswordBlocklist());
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('registration.common_password');
        $policy->validate($password, 'InventedReader', 'InboxReader@example.invalid');
    }

    #[DataProvider('acceptedPasswords')]
    public function testOriginalLongUnicodeAndWhitespaceBytesRemainSignificant(string $password): void
    {
        (new PasswordPolicy([], corpus: new PasswordBlocklist()))->validate(
            $password,
            'InventedReader',
            'reader@example.invalid',
        );
        $hasher = (new PasswordHasherFactory(['local' => ['algorithm' => 'auto', 'cost' => 4]]))->getPasswordHasher(
            'local',
        );
        $hash = $hasher->hash($password);
        self::assertTrue($hasher->verify($hash, $password));
        self::assertFalse($hasher->verify($hash, substr($password, 0, -1) . 'x'));
    }

    public function testMissingCorpusFailsClosedWithoutReturningItsPath(): void
    {
        try {
            new PasswordBlocklist('/invented/missing/password-corpus');
            self::fail('Missing installed policy must fail.');
        } catch (RuntimeException $failure) {
            self::assertSame('security.password_corpus_unavailable', $failure->getMessage());
        }
    }

    public function testEmptyOrCorruptCorpusFailsClosed(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'calendify-corpus-unit-');
        self::assertIsString($file);
        try {
            file_put_contents($file, str_repeat('0', 64) . "\n");
            $this->expectException(RuntimeException::class);
            new PasswordBlocklist($file);
        } finally {
            unlink($file);
        }
    }

    public function testLongPasswordTailAndUnicodeNormalizationAreNotInterchangeable(): void
    {
        $hasher = (new PasswordHasherFactory(['local' => ['algorithm' => 'auto', 'cost' => 4]]))->getPasswordHasher(
            'local',
        );
        $prefix = str_repeat('x', 72);
        self::assertFalse(
            $hasher->verify($hasher->hash($prefix . 'first invented tail'), $prefix . 'different invented tail'),
        );
        self::assertFalse($hasher->verify($hasher->hash('é invented phrase'), "e\u{0301} invented phrase"));
        self::assertFalse($hasher->verify($hasher->hash(' invented phrase '), 'invented phrase'));
    }
}
