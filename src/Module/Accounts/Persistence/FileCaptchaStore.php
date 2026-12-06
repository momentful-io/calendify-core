<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Persistence;

use Calendify\Core\Api\Exception\EnvironmentFailure;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Integration\Contract\IdentityAccess\CaptchaStore;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\CaptchaMedia;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\CaptchaState;
use Calendify\Core\Shared\SchemaTables as Tables;
use Calendify\Core\Shared\Security\PrivateSecurityDirectory;
use Closure;
use PDO;
use PDOException;

/** Ephemeral private SQLite format 1; indexed expiry cleanup and atomic conditional consumption.
 * @internal
 */
final class FileCaptchaStore implements CaptchaStore
{
    private ?PDO $connection = null;

    public function __construct(private readonly PrivateSecurityDirectory $directory) {}

    public function put(string $key, CaptchaState $state, int $now): void
    {
        $this->key($key);
        if (!preg_match('/\A[0-9a-f]{64}\z/', $state->requester)
            || !preg_match(
                '/\A[0-9a-f]{64}\z/',
                $state->answerHash,
            )
            || !\in_array($state->purpose, ['registration', 'password_reset'], true)
            || $state->expiresAt <= $now
            || $state->expiresAt > $now + 900
            || \strlen($state->media->image) > 65536) {
            throw new InvalidInput('captcha.invalid_state');
        }
        $this->atomic(function (PDO $database) use ($key, $state, $now): void {
            $cleanup = $database->prepare(
                'DELETE FROM ' . Tables::CHALLENGE . ' WHERE id IN (SELECT id FROM ' . Tables::CHALLENGE
                . ' WHERE expires_at<=? ORDER BY expires_at LIMIT 100)',
            );
            $cleanup->execute([$now]);
            $insert = $database->prepare(
                'INSERT INTO ' . Tables::CHALLENGE
                . '(id,purpose,requester,expires_at,answer_hash,image) VALUES(?,?,?,?,?,?)',
            );
            $insert->bindValue(1, $key);
            $insert->bindValue(2, $state->purpose);
            $insert->bindValue(3, $state->requester);
            $insert->bindValue(4, $state->expiresAt, PDO::PARAM_INT);
            $insert->bindValue(5, $state->answerHash);
            $insert->bindValue(6, $state->media->image, PDO::PARAM_LOB);
            $insert->execute();
        });
    }

    private function key(string $key): void
    {
        if (!preg_match('/\A[0-9a-f]{64}\z/', $key)) {
            throw new InvalidInput('captcha.invalid_key');
        }
    }

    /** @template T
     * @param Closure(PDO):T $work
     *
     * @return T
     */
    private function atomic(Closure $work): mixed
    {
        $database = $this->database();
        $begun = false;
        try {
            $database->exec('BEGIN IMMEDIATE');
            $begun = true;
            $result = $work($database);
            $database->exec('COMMIT');

            return $result;
        } catch (PDOException) {
            if ($begun) {
                $database->exec('ROLLBACK');
            }
            throw new EnvironmentFailure(
                'captcha.storage_unavailable',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
    }

    private function database(): PDO
    {
        $path = $this->directory->value() . '/captcha.sqlite';
        $this->privateFile($path);
        if (null !== $this->connection) {
            return $this->connection;
        }
        try {
            $database = new PDO('sqlite:' . $path, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $database->exec('PRAGMA busy_timeout=250');
            $database->exec('PRAGMA journal_mode=WAL');
            $database->exec('PRAGMA synchronous=FULL');
            $this->initialize($database);
            $this->connection = $database;

            return $database;
        } catch (PDOException) {
            throw new EnvironmentFailure(
                'captcha.storage_unavailable',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
    }

    private function privateFile(string $path): void
    {
        $this->createFile($path);
        $stat = @lstat($path);
        if (false === $stat || !is_file($path) || is_link($path) || 1 !== $stat['nlink']
            || 0 !== ($stat['mode'] & 0077)) {
            throw new EnvironmentFailure(
                'captcha.storage_unavailable',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
    }

    private function createFile(string $path): void
    {
        if (!file_exists($path) && !is_link($path)) {
            $file = @fopen($path, 'x+b');
            if (false !== $file) {
                $changed = chmod($path, 0600);
                fclose($file);
                if (!$changed) {
                    throw new EnvironmentFailure(
                        'captcha.storage_unavailable',
                        failureKind: FailureKind::Unavailable,
                        failureCode: 'capability.unavailable',
                    );
                }
            }
        }
    }

    private function initialize(PDO $database): void
    {
        $database->exec('BEGIN IMMEDIATE');
        $versionState = $database->query('PRAGMA user_version')
            ?: throw new EnvironmentFailure(
                'captcha.storage_unavailable',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        $applicationState = $database->query('PRAGMA application_id')
            ?: throw new EnvironmentFailure(
                'captcha.storage_unavailable',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        $tables = $database->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table'")
            ?: throw new EnvironmentFailure(
                'captcha.storage_unavailable',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        $version = (int) $versionState->fetchColumn();
        $application = (int) $applicationState->fetchColumn();
        if (0 === $version && 0 === $application && 0 === (int) $tables->fetchColumn()) {
            $database->exec(
                'CREATE TABLE ' . Tables::CHALLENGE
                . '(id TEXT PRIMARY KEY,purpose TEXT NOT NULL,requester TEXT NOT NULL,expires_at INTEGER NOT NULL,answer_hash TEXT NOT NULL,image BLOB NOT NULL)',
            );
            $database->exec('CREATE INDEX challenge_expiry ON ' . Tables::CHALLENGE . '(expires_at)');
            $database->exec('PRAGMA application_id=1128353876');
            $database->exec('PRAGMA user_version=1');
        } elseif (1 !== $version || 1128353876 !== $application) {
            $database->exec('ROLLBACK');
            throw new EnvironmentFailure(
                'captcha.storage_invalid',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
        $database->exec('COMMIT');
    }

    public function peek(string $key): ?CaptchaState
    {
        $this->key($key);
        try {
            $select = $this
                ->database()->prepare(
                    'SELECT purpose,requester,expires_at,answer_hash,image FROM ' . Tables::CHALLENGE . ' WHERE id=?',
                );
            $select->execute([$key]);
            $row = $select->fetch(PDO::FETCH_ASSOC);
            if (false === $row) {
                return null;
            }

            return new CaptchaState(
                (string) $row['purpose'],
                (int) $row['expires_at'],
                (string) $row['requester'],
                (string) $row['answer_hash'],
                new CaptchaMedia((string) $row['image']),
            );
        } catch (PDOException) {
            throw new EnvironmentFailure(
                'captcha.storage_unavailable',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
    }

    public function take(string $key, string $purpose, string $requester, int $now): ?string
    {
        $this->key($key);

        return $this->atomic(function (PDO $database) use ($key, $purpose, $requester, $now): ?string {
            $select = $database->prepare(
                'SELECT answer_hash FROM ' . Tables::CHALLENGE
                . ' WHERE id=? AND purpose=? AND requester=? AND expires_at>?',
            );
            $select->execute([$key, $purpose, $requester, $now]);
            $value = $select->fetchColumn();
            if (false === $value) {
                return null;
            }
            $database->prepare('DELETE FROM ' . Tables::CHALLENGE . ' WHERE id=?')->execute([$key]);

            return (string) $value;
        });
    }
}
