<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Log;

use Calendify\Core\Api\Exception\InvalidInput;
use SensitiveParameter;
use Stringable;

/** Closed operational vocabulary/projections shared by host logging and privileged diagnostics. */
final class OperationalRecords
{
    public const MAX_BYTES = 1048576;
    private const TIMESTAMP = '[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:\\.[0-9]{1,6})?(?:Z|[+-][0-9]{2}:[0-9]{2})';
    private const API = 'calendify.api.request route={route} method={method} status={status} correlation={correlation} elapsed_ms={elapsed_ms}';
    private const EVENTS = [
        'account.administration_failed',
        'account.identity_action_unavailable',
        'account.password_action_unavailable',
        'diagnostics.inspection_failed',
        'publication.audience_command_failed',
        'account.provider_management_unavailable',
        'account.provider_proof_unavailable',
        'calendar.request_unavailable',
        'captcha.form_unavailable',
        'captcha.media_unavailable',
        'configuration.inspection_failed',
        'credential.administration_failed',
        'editor.request_unavailable',
        'erasure.committed_log_write_failed',
        'erasure.file_cleanup_pending',
        'erasure.continuation_pending',
        'erasure.delivery_pending',
        'erasure.journal_setup_refused',
        'erasure.recovery_refused',
        'erasure.recovery_administrator_assigned',
        'freshness.operation_failed',
        'installation.serving_refused',
        'moderation.command_failed',
        'profile.request_unavailable',
        'provider.request_unavailable',
        'registration.defaults_failed',
        'registration.request_unavailable',
        'retention.operation_failed',
        'roles.administration_failed',
        'setup.denied',
        'setup.unavailable',
        'time_data.operation_failed',
        'ui.sign_in_unavailable',
        'ui.social_metadata_unavailable',
        'ui.social_sign_in_unavailable',
        'registration.confirmation_delivery_failed',
        'account.email_change_delivery_failed',
        'account.reset_delivery_failed',
        'native.request_unavailable',
        'native.request_deadline_exhausted',
        'native.request_steps_exhausted',
        'native.request_outputs_exhausted',
        'native.request_bytes_exhausted',
        'native.request_depth_exhausted',
    ];

    public static function event(string|Stringable $message): string
    {
        if (!\is_string($message)) {
            return 'host.diagnostic';
        }
        if (\in_array($message, self::EVENTS, true)) {
            return $message;
        }

        return match ($message) {
            self::API => 'calendify.api.request',
            'editor.invalid_form source={source} line={line}' => 'editor.invalid_form',
            'media.upload.refused reason={reason}' => 'media.upload.refused',
            'Authenticator successful!' => 'security.authentication_success',
            default => 'host.diagnostic',
        };
    }

    /** @return array{items:list<array{occurredAt:?string,level:string,event:string,failureClass:?string,correlation:?string,status:?int}>,more:bool,recognizedRecords:int,ignoredLines:int} */
    public static function errors(#[SensitiveParameter] string $input, int $limit): array
    {
        if (\strlen($input) > self::MAX_BYTES || $limit < 1 || $limit > 1000) {
            throw new InvalidInput('diagnostics.invalid_input');
        }
        $items = [];
        $recognized = 0;
        $ignored = 0;
        $matches = 0;
        foreach (array_reverse(explode("\n", $input)) as $line) {
            if ('' === trim($line)) {
                continue;
            }
            $record = self::record(rtrim($line, "\r"));
            if (null === $record) {
                ++$ignored;
                continue;
            }
            ++$recognized;
            if (!self::isError($record)) {
                continue;
            }
            ++$matches;
            if (\count($items) < $limit) {
                $items[] = $record;
            }
        }

        return [
            'items' => $items,
            'more' => $matches > $limit,
            'recognizedRecords' => $recognized,
            'ignoredLines' => $ignored,
        ];
    }

    /** @return array{occurredAt:?string,level:string,event:string,failureClass:?string,correlation:?string,status:?int}|null */
    private static function record(#[SensitiveParameter] string $line): ?array
    {
        if (!preg_match(
            '/^(?:\[[^\]\r\n]{1,64}\] )?(?:(' . self::TIMESTAMP
            . ') )?\[(debug|info|notice|warning|error|critical|alert|emergency)\] ([a-z][a-z0-9_.-]{0,95})(?= |$)/D',
            $line,
            $match,
        )) {
            return null;
        }
        $level = $match[2];
        $event = $match[3];
        if (!\in_array(
            $event,
            [
                ...self::EVENTS,
                'host.diagnostic',
                'calendify.api.request',
                'security.authentication_success',
                'editor.invalid_form',
                'media.upload.refused',
            ],
            true,
        )) {
            return null;
        }
        $timestamp = '' === $match[1] ? null : $match[1];
        $failure = preg_match('/(?:^| )failure_class=([A-Za-z_][A-Za-z0-9_\\\\]{0,254})(?= |$)/D', $line, $error)
            ? $error[1] : null;
        $correlation = preg_match('/(?:^| )correlation=([0-9a-f]{32})(?= |$)/D', $line, $key) ? $key[1] : null;
        $status = preg_match('/(?:^| )status=([1-5][0-9]{2})(?= |$)/D', $line, $code) ? (int) $code[1] : null;

        return [
            'occurredAt' => $timestamp,
            'level' => $level,
            'event' => $event,
            'failureClass' => $failure,
            'correlation' => $correlation,
            'status' => $status,
        ];
    }

    /** @param array{level:string,event:string,status:?int} $record */
    private static function isError(array $record): bool
    {
        return \in_array($record['level'], ['warning', 'error', 'critical', 'alert', 'emergency'], true)
            || ('calendify.api.request' === $record['event'] && ($record['status'] ?? 0) >= 500);
    }
}
