<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Payload;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Shared\Json\StrictJson;
use SensitiveParameter;
use stdClass;

/** Closed email-change action bytes; normalization/current policy remain Core decisions.
 * @internal
 */
final readonly class EmailChangePayload
{
    public const string SCHEMA = 'urn:calendify:payload:action-email-change:1';

    public function encode(#[SensitiveParameter] string $email): string
    {
        return json_encode(['schema' => self::SCHEMA, 'data' => ['email' => $email]], \JSON_THROW_ON_ERROR);
    }

    public function email(#[SensitiveParameter] string $raw): string
    {
        $value = (new StrictJson(maxBytes: 4096))->decode($raw);
        if (!$value instanceof stdClass || ($value->schema ?? null) !== self::SCHEMA
            || 2 !== \count(
                get_object_vars($value),
            )
            || !isset($value->data)
            || !$value->data instanceof stdClass
            || 1 !== \count(get_object_vars($value->data))
            || !isset($value->data->email)
            || !\is_string($value->data->email)) {
            throw new OperationFailed('email_change.invalid_or_expired');
        }

        return $value->data->email;
    }
}
