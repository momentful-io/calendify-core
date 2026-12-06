<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Time;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Temporal\Value\Civil\FoldPolicy;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Definition\OccurrenceException;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Shared\Json\PayloadValidator;
use Calendify\Core\Shared\Json\StrictJson;
use stdClass;

/** Interpret the current common patch; unsupported typed state fails explicitly.
 * @internal
 */
final readonly class RuleExceptions
{
    private PayloadValidator $payloads;

    public function __construct()
    {
        $this->payloads = new PayloadValidator(
            [(string) file_get_contents(\dirname(__DIR__, 3) . '/resources/schema/occurrence-patch-1.schema.json')],
        );
    }

    /** @param array<string, string|null> $row */
    public function parse(array $row): OccurrenceException
    {
        $raw = $row['patch'] ?? throw new InvalidInput('time.invalid_exception');
        $data = $this->patch($raw);
        $time = null;
        if (null !== $row['replacement_shape']) {
            $time = OccurrenceTime::fromColumns(['shape' => $row['replacement_shape']] + $row);
        }

        return new OccurrenceException(
            $row['original_key'] ?? '',
            $row['action'] ?? '',
            $time,
            $this->authoredTime($data, $time),
        );
    }

    private function patch(string $raw): stdClass
    {
        if (\strlen($raw) > 65536) {
            throw new InvalidInput('time.exception_too_large');
        }
        $this->payloads->validate($raw, 'urn:calendify:payload:occurrence-patch:1');
        $value = (new StrictJson())->decode($raw);
        if (!$value instanceof stdClass || !$value->data instanceof stdClass) {
            throw new InvalidInput('time.invalid_exception');
        }
        $data = $value->data;
        foreach (['media', 'roomId', 'trackId', 'formatId', 'attributes'] as $unsupported) {
            if (property_exists($data, $unsupported)) {
                throw new OperationFailed(
                    'time.exception_capability_unavailable',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'capability.unavailable',
                );
            }
        }

        return $data;
    }

    /** @return array<string, string|null> */
    private function authoredTime(stdClass $data, ?OccurrenceTime $time): array
    {
        if (!isset($data->time)) {
            return [];
        }
        if (!$data->time instanceof stdClass || null === $time) {
            throw new OperationFailed('time.exception_bounds_mismatch');
        }
        $authoredTime = $this->patchTime($data->time)->columns();
        if (OccurrenceTime::fromColumns($authoredTime)->columns() !== $time->columns()) {
            throw new OperationFailed('time.exception_bounds_mismatch');
        }

        return $authoredTime;
    }

    /** Input has already passed the installed occurrence-patch schema. */
    private function patchTime(stdClass $data): FixedTimeDefinition
    {
        if ('zoned' !== $data->shape) {
            return FixedTimeDefinition::date(
                (string) $data->startDate,
                isset($data->endDate) ? (string) $data->endDate : null,
                'unknown' === $data->shape,
            );
        }
        if ('reject' !== $data->gap) {
            throw new OperationFailed(
                'time.exception_capability_unavailable',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }

        return FixedTimeDefinition::zoned(
            str_replace(' ', 'T', (string) $data->localStart),
            isset($data->localEnd) ? str_replace(' ', 'T', (string) $data->localEnd) : null,
            (string) $data->timezone,
            FoldPolicy::from((string) $data->fold),
            FoldPolicy::from((string) $data->endFold),
            (string) $data->durationMode,
        );
    }

    /** @return array<string, array<string, string|null>|null> */
    public function texts(string $raw): array
    {
        $data = $this->patch($raw);
        if (!isset($data->texts)) {
            return [];
        }
        if (!$data->texts instanceof stdClass) {
            throw new OperationFailed(
                'time.invalid_exception',
                failureKind: FailureKind::InvalidInput,
                failureCode: 'request.invalid',
            );
        }
        $texts = [];
        foreach (get_object_vars($data->texts) as $locale => $fields) {
            $language = strtolower($locale);
            if (array_key_exists($language, $texts)) {
                throw new OperationFailed('time.duplicate_override_locale');
            }
            $texts[$language] = null === $fields ? null : $this->textFields($fields);
        }

        return $texts;
    }

    /** @return array<string, string|null> */
    private function textFields(mixed $fields): array
    {
        if (!$fields instanceof stdClass) {
            throw new OperationFailed(
                'time.invalid_exception',
                failureKind: FailureKind::InvalidInput,
                failureCode: 'request.invalid',
            );
        }
        $result = [];
        foreach (['title', 'summary', 'body'] as $field) {
            if (property_exists($fields, $field)) {
                $result[$field] = null === $fields->{$field} ? null : (string) $fields->{$field};
            }
        }

        return $result;
    }
}
