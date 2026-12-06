<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Privacy;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Media\Dto\MediaPatch;
use Calendify\Core\Api\Media\Value\RightsDeclaration;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Media\Storage\LocalOriginalStorage;
use Calendify\Core\Module\Privacy\ErasureLog;
use Calendify\Core\Tests\Fixtures\Accounts\SecurityServices as SecurityFactory;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Media\SyntheticImages;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Doctrine\DBAL\ParameterType;
use DomainException;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/** Invented rights/originals only; former verifier gets no current media grant or payload. */
final class ErasureConfirmationRightsTest extends TestCase
{
    private PublicationScenario $scenario;
    private CoreFactory $core;
    private ErasureLog $log;
    private string $directory;

    /** @return iterable<string,array{string,string}> */
    public static function unsupported(): iterable
    {
        yield 'unknown schema' => ['schema', 'media.unsupported_payload'];
        yield 'unresolved custody' => ['custody', 'erasure.original_or_ownership_reconciliation_required'];
    }

    public function testFormerConfirmerErasesWithoutMediaAccessAndPreservesCurrentRightsCustodyOriginalAndPrivateChangeNoninterference(
    ): void {
        [$subject, $asset] = $this->fixture();
        $media = $this->core->media(new LocalOriginalStorage($this->directory . '/media'));
        $before = $media->original($this->scenario->owner, $asset)->content();
        $this->failure(fn() => $media->asset($subject, $asset), 'resource.not_found');
        // Explicit valid synthetic operator edit preserving the old verifier, never a private source record.
        $this->scenario->connection->executeStatement(
            "UPDATE media_asset SET rights=JSON_SET(rights,'$.data.usageNotes',?),version=version+1 WHERE public_uuid=?",
            ['Current necessary licence terms', $asset->bytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
        $this->failure(fn() => $media->asset($subject, $asset), 'resource.not_found');
        $api = (new SecurityFactory(
            $this->scenario->connection,
            $this->scenario->accounts->clock,
            $this->scenario->accounts->securityDirectory,
            str_repeat('synthetic-only-key', 3),
        ))
            ->accountErasure($this->scenario->accounts->hasher, $this->log);
        $receipt = $api->confirm($subject, TestAccounts::PASSWORD, $this->scenario->accounts->address);
        self::assertFalse($receipt->cleanupPending);
        self::assertTrue($receipt->logRecorded);
        self::assertFalse($this->exists($subject));
        $rights = json_decode($this->rights($asset), true, flags: \JSON_THROW_ON_ERROR)['data'];
        self::assertArrayNotHasKey('confirmedBy', $rights);
        self::assertSame('cleared', $rights['status']);
        self::assertSame('LicenseRef-Permission', $rights['license']);
        self::assertSame('Required credit', $rights['rightsHolder']);
        self::assertSame('Current necessary licence terms', $rights['usageNotes']);
        self::assertArrayHasKey('confirmedAt', $rights);
        self::assertSame($before, $media->original($this->scenario->owner, $asset)->content());
        self::assertSame(
            $this->scenario->accounts->internal($this->scenario->owner),
            (string) $this->scenario->connection->fetchOne(
                'SELECT uploaded_by FROM media_asset WHERE public_uuid=?',
                [$asset->bytes()],
                [ParameterType::BINARY],
            ),
        );
        self::assertArrayHasKey((string) $subject->id, $this->log->accounts($this->scenario->accounts->clock->now()));
    }

    /** @return array{AuthenticatedAccount,Identity} */
    private function fixture(): array
    {
        $scenario = $this->scenario;
        $media = $this->core->media(new LocalOriginalStorage($this->directory . '/media'));
        $asset = $media->upload(
            $scenario->owner,
            Identity::create(),
            SyntheticImages::png(),
            new RightsDeclaration(),
            $scenario->publisher,
        );
        $subject = $scenario->editor('Confirmer', ['media.manage']);
        $media->update(
            $subject,
            $asset->id,
            $asset->version,
            MediaPatch::empty()->withRights(
                new RightsDeclaration('cleared', 'LicenseRef-Permission', 'Required credit', 'Necessary usage terms'),
            ),
        );
        $assignment = $scenario->connection->fetchOne(
            'SELECT public_uuid FROM role_assignment WHERE account_id=? AND publisher_id IS NOT NULL',
            [$scenario->accounts->internal($subject)],
        );
        self::assertIsString($assignment);
        $this->core->roleAssignments()->revoke($scenario->admin, Identity::fromBytes($assignment));
        $subject = $scenario->accounts->login->password(
            'Confirmer',
            TestAccounts::PASSWORD,
            $scenario->accounts->address,
        );

        return [$subject, $asset->id];
    }

    private function failure(callable $operation, string $code): void
    {
        try {
            $operation();
            self::fail('Expected ' . $code);
        } catch (DomainException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    private function exists(AuthenticatedAccount $account): bool
    {
        return false !== $this->scenario->connection->fetchOne(
            'SELECT id FROM account WHERE public_uuid=?',
            [$account->id->bytes()],
            [ParameterType::BINARY],
        );
    }

    private function rights(Identity $asset): string
    {
        return (string) $this->scenario->connection->fetchOne(
            'SELECT rights FROM media_asset WHERE public_uuid=?',
            [$asset->bytes()],
            [ParameterType::BINARY],
        );
    }

    public function testUploaderWorkStillRefusesBeforeDisablingEvenWithAnotherGenuineCustodian(): void
    {
        [$subject, $asset] = $this->fixture();
        $this->scenario->connection->executeStatement(
            'UPDATE media_asset SET uploaded_by=? WHERE public_uuid=?',
            [$this->scenario->accounts->internal($subject), $asset->bytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
        $api = (new SecurityFactory(
            $this->scenario->connection,
            $this->scenario->accounts->clock,
            $this->scenario->accounts->securityDirectory,
            str_repeat('synthetic-only-key', 3),
        ))
            ->accountErasure($this->scenario->accounts->hasher, $this->log);
        $this->failure(fn() => $api->confirm($subject, TestAccounts::PASSWORD, $this->scenario->accounts->address),
            'erasure.original_or_ownership_reconciliation_required');
        self::assertTrue($this->exists($subject));
        self::assertSame(0, count($this->log->accounts($this->scenario->accounts->clock->now())));
        self::assertSame(0, (int) $this->scenario->connection->fetchOne('SELECT COUNT(*) FROM account_cleanup'));
        self::assertStringContainsString((string) $subject->id, $this->rights($asset));
    }

    #[DataProvider('unsupported')]
    public function testUnsupportedRightsOrCustodyRefusesWithoutErasureOrSuccessLog(string $kind, string $code): void
    {
        [$subject, $asset] = $this->fixture();
        if ('schema' === $kind) {
            $this->scenario->connection->executeStatement(
                "UPDATE media_asset SET rights=JSON_SET(rights,'$.schema','urn:calendify:payload:media-rights:99') WHERE public_uuid=?",
                [$asset->bytes()],
                [ParameterType::BINARY],
            );
        } else {
            $this->scenario->connection->executeStatement(
                'UPDATE ownership_scope SET resolved=0 WHERE media_asset_id=(SELECT id FROM media_asset WHERE public_uuid=?)',
                [$asset->bytes()],
                [ParameterType::BINARY],
            );
        }
        $raw = $this->rights($asset);
        $api = (new SecurityFactory(
            $this->scenario->connection,
            $this->scenario->accounts->clock,
            $this->scenario->accounts->securityDirectory,
            str_repeat('synthetic-only-key', 3),
        ))
            ->accountErasure($this->scenario->accounts->hasher, $this->log);
        $this->failure(fn() => $api->confirm($subject, TestAccounts::PASSWORD, $this->scenario->accounts->address),
            $code);
        self::assertTrue($this->exists($subject));
        self::assertSame($raw, $this->rights($asset));
        self::assertSame([], $this->log->accounts($this->scenario->accounts->clock->now()));
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 with the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->scenario = new PublicationScenario();
        $this->core = new CoreFactory($this->scenario->connection, $this->scenario->accounts->clock);
        $this->directory = sys_get_temp_dir() . '/calendify-erasure-rights-' . bin2hex(random_bytes(12));
        $this->log = new ErasureLog($this->directory . '/log');
    }

    protected function tearDown(): void
    {
        if (isset($this->scenario)) {
            $this->scenario->connection->close();
        }
        if (isset($this->directory) && is_dir($this->directory)) {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->directory);
        }
    }
}
