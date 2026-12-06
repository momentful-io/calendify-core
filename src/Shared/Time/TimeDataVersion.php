<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Time;

use Calendify\Core\Api\Exception\EnvironmentFailure;
use Calendify\Core\Api\Exception\Value\FailureKind;

/** Runtime time-rule data identity; no host/application secret paths are accepted. @internal */
final class TimeDataVersion
{
    public function current(): string
    {
        $version = timezone_version_get();
        if ('0.system' !== $version) {
            return 'php-tzdb:' . $version;
        }
        $path = '/usr/share/zoneinfo/tzdata.zi';
        $digest = is_file($path) ? hash_file('sha256', $path) : false;
        if (false === $digest) {
            throw new EnvironmentFailure(
                'time.data_version_unavailable',
                failureKind: FailureKind::Unavailable,
                failureCode: 'installation.unavailable',
            );
        }

        return 'system-tzdb:sha256:' . $digest;
    }
}
