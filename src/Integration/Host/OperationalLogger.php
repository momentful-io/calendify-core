<?php

declare(strict_types=1);

namespace Calendify\Core\Integration\Host;

use Calendify\Core\Shared\Log\OperationalRecords;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Stringable;
use Throwable;

/** Host log redaction boundary for ordinary files. Public UUIDs are permitted metadata.
 * Unknown framework/extension messages retain severity and safe failure class, never raw text,
 * request data, Throwable objects, interpolation arguments or arbitrary Stringable evaluation.
 */
final class OperationalLogger extends AbstractLogger
{
    public function __construct(private readonly LoggerInterface $sink) {}

    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $event = OperationalRecords::event($message);
        $metadata = $this->failure($context);
        if (\in_array($event, ['calendify.api.request', 'installation.serving_refused'], true)
            || str_starts_with(
                $event,
                'native.request_',
            )) {
            $metadata += $this->request($context);
        }
        foreach (array_keys($metadata) as $key) {
            $event .= ' ' . $key . '={' . $key . '}';
        }
        $this->sink->log($level, $event, $metadata);
    }

    /** @param array<string,mixed> $context
     * @return array<string,string>
     */
    private function failure(array $context): array
    {
        $exception = $context['exception'] ?? null;
        $class = $exception instanceof Throwable
            ? $exception::class
            : ($context['failure_class'] ?? $context['diagnostic'] ?? null);
        if (\is_string($class) && \strlen($class) <= 255 && preg_match('/\A[A-Za-z_][A-Za-z0-9_\\\\]*\z/D', $class)
            && class_exists($class, false)) {
            return ['failure_class' => $class];
        }

        return [];
    }

    /** Route/path and all identity-dependent context are deliberately absent.
     * @param array<string,mixed> $context
     *
     * @return array<string,int|float|string>
     */
    private function request(array $context): array
    {
        $result = [];
        $actor = $context['actor'] ?? null;
        if (\is_string($actor) && preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/D', $actor)) {
            $result['actor'] = $actor;
        }
        if (\in_array($context['method'] ?? null, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'], true)) {
            $result['method'] = $context['method'];
        }
        $status = $this->status($context['status'] ?? null);
        if (null !== $status) {
            $result['status'] = $status;
        }
        $correlation = $context['correlation'] ?? null;
        if (\is_string($correlation) && preg_match('/\A[0-9a-f]{32}\z/D', $correlation)) {
            $result['correlation'] = $correlation;
        }
        $elapsed = $this->elapsed($context['elapsed_ms'] ?? null);
        if (null !== $elapsed) {
            $result['elapsed_ms'] = $elapsed;
        }

        return $result;
    }

    /** Accept only a valid HTTP status for redacted request metadata. */
    private function status(mixed $value): ?int
    {
        return \is_int($value) && $value >= 100 && $value <= 599 ? $value : null;
    }

    private function elapsed(mixed $value): int|float|null
    {
        return (\is_int($value) || \is_float($value)) && is_finite($value) && $value >= 0 ? $value : null;
    }
}
