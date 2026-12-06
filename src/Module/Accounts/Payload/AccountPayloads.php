<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Payload;

use Calendify\Core\Api\Exception\EnvironmentFailure;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Preferences\AccountPreferences;
use Calendify\Core\Shared\Json\StrictJson;
use InvalidArgumentException;
use Opis\JsonSchema\Validator;
use stdClass;

/** Read known account fields and preserve untouched metadata; callers cannot submit arbitrary JSON.
 * @internal
 */
final readonly class AccountPayloads
{
    private Validator $validator;
    /** @var array<string, stdClass> */
    private array $schemas;

    public function __construct()
    {
        $schemas = [];
        foreach (['profile', 'preferences'] as $field) {
            $raw = @file_get_contents(\dirname(__DIR__, 4) . '/resources/schema/account-' . $field . '-1.schema.json');
            if (false === $raw) {
                throw new EnvironmentFailure(
                    'account.settings_unavailable',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'account.unavailable',
                );
            }
            $schema = (new StrictJson())->decode($raw);
            if (!$schema instanceof stdClass) {
                throw new EnvironmentFailure(
                    'account.settings_unavailable',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'account.unavailable',
                );
            }
            $schemas[$field] = $schema;
        }
        $this->schemas = $schemas;
        // Inline installed schemas contain no remote references. Unknown metadata envelopes
        // are structurally checked but their provider data is neither edited nor re-encoded.
        $this->validator = new Validator();
    }

    public function data(string $raw, string $field): stdClass
    {
        try {
            $value = (new StrictJson())->decode($raw);
        } catch (InvalidArgumentException) {
            throw new EnvironmentFailure(
                'account.settings_unavailable',
                failureKind: FailureKind::Unavailable,
                failureCode: 'account.unavailable',
            );
        }
        if (!$value instanceof stdClass || !isset($value->data) || !$value->data instanceof stdClass
            || !isset($this->schemas[$field])
            || !$this->validator
                ->validate($value, $this->schemas[$field])->isValid()) {
            throw new EnvironmentFailure(
                'account.settings_unavailable',
                failureKind: FailureKind::Unavailable,
                failureCode: 'account.unavailable',
            );
        }

        return $value->data;
    }

    public function preferences(stdClass $data): AccountPreferences
    {
        $notifications = property_exists($data, 'notifications') ? $data->notifications : new stdClass();
        if (!$notifications instanceof stdClass) {
            throw new EnvironmentFailure(
                'account.settings_unavailable',
                failureKind: FailureKind::Unavailable,
                failureCode: 'account.unavailable',
            );
        }
        $week = property_exists($data, 'weekStartsOn') ? $data->weekStartsOn : 1;
        if (!\is_int($week)) {
            throw new EnvironmentFailure(
                'account.settings_unavailable',
                failureKind: FailureKind::Unavailable,
                failureCode: 'account.unavailable',
            );
        }

        try {
            return new AccountPreferences(
                $this->text($data, 'locale', 'en'),
                $this->text($data, 'timezone', 'UTC'),
                $this->text($data, 'theme', 'system'),
                $this->text($data, 'view', 'stream'),
                $week,
                $this->flag($notifications, 'publication'),
                $this->flag($notifications, 'reminder'),
                $this->flag($notifications, 'system'),
            );
        } catch (InvalidArgumentException) {
            throw new EnvironmentFailure(
                'account.settings_unavailable',
                failureKind: FailureKind::Unavailable,
                failureCode: 'account.unavailable',
            );
        }
    }

    public function text(stdClass $data, string $key, string $default = ''): string
    {
        $value = property_exists($data, $key) ? $data->{$key} : $default;
        if (!\is_string($value)) {
            throw new EnvironmentFailure(
                'account.settings_unavailable',
                failureKind: FailureKind::Unavailable,
                failureCode: 'account.unavailable',
            );
        }

        return $value;
    }

    private function flag(stdClass $data, string $key): bool
    {
        $value = property_exists($data, $key) ? $data->{$key} : false;
        if (!\is_bool($value)) {
            throw new EnvironmentFailure(
                'account.settings_unavailable',
                failureKind: FailureKind::Unavailable,
                failureCode: 'account.unavailable',
            );
        }

        return $value;
    }
}
