<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Authentication;

use Calendify\Core\Api\Exception\EnvironmentFailure;
use SensitiveParameter;

/** Pinned public common/breached-password hashes, searched locally without a network request.
 * @internal
 */
final readonly class PasswordBlocklist
{
    private const string CHECKSUM = '372692b794c2c273992e705f5d512d85559e2e96f937b65f6b79cbedd1380cb2';
    private const int ENTRIES = 97747;

    private string $hashes;

    public function __construct(string $file = __DIR__ . '/../../../../resources/security/ncsc-common-breached.sha256')
    {
        $hashes = @file_get_contents($file);
        if (false === $hashes || \strlen($hashes) !== self::ENTRIES * 65
            || !hash_equals(
                self::CHECKSUM,
                hash('sha256', $hashes),
            )) {
            throw new EnvironmentFailure('security.password_corpus_unavailable');
        }
        $this->hashes = $hashes;
    }

    public function contains(#[SensitiveParameter] string $password): bool
    {
        $hash = hash('sha256', strtolower($password));
        $low = 0;
        $high = self::ENTRIES - 1;
        while ($low <= $high) {
            $middle = intdiv($low + $high, 2);
            $comparison = strcmp(substr($this->hashes, $middle * 65, 64), $hash);
            if (0 === $comparison) {
                return true;
            }
            if ($comparison < 0) {
                $low = $middle + 1;
            } else {
                $high = $middle - 1;
            }
        }

        return false;
    }
}
