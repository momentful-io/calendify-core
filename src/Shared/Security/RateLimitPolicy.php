<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Security;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\Value\FailureKind;

/** Trusted installation limits. Bucket identity, durable state and success resets remain separate. */
final readonly class RateLimitPolicy
{
    /** @var array<string, array{int,string}> */
    private const array DEFAULTS = [
        'registration-global' => [1000, '1 day'],
        'registration-address' => [20, '1 day'],
        'registration-target' => [10, '1 hour'],
        'confirmation-address' => [30, '15 minutes'],
        'login-address' => [30, '15 minutes'],
        'login-account' => [5, '15 minutes'],
        'client-address' => [60, '15 minutes'],
        'client-credential' => [10, '15 minutes'],
        'api-address' => [300, '1 minute'],
        'refresh-address' => [60, '15 minutes'],
        'refresh-token' => [10, '15 minutes'],
        'reset-address' => [20, '1 hour'],
        'reset-target' => [3, '1 hour'],
        'reset-consumption' => [20, '15 minutes'],
        'sensitive-address' => [20, '15 minutes'],
        'sensitive-owner' => [5, '15 minutes'],
        'captcha-issue-address' => [120, '1 hour'],
        'captcha-issue-global' => [10000, '1 day'],
        'captcha-resource-address' => [600, '1 hour'],
        'captcha-answer-address' => [120, '1 hour'],
        'social-start-address' => [30, '15 minutes'],
    ];

    /** @var array<string,int> */
    private array $overrides;

    /** @param array<array-key,mixed> $overrides */
    public function __construct(array $overrides = [])
    {
        $validated = [];
        foreach ($overrides as $name => $value) {
            if (!\is_string($name) || !isset(self::DEFAULTS[$name]) || !\is_int($value) || $value < 1
                || $value > 10000000) {
                throw new InvalidInput(
                    'security.invalid_limit',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'security.unavailable',
                );
            }
            $validated[$name] = $value;
        }
        $this->overrides = $validated;
    }

    /** @return array<string,array{limit:int,interval:string}> */
    public function entries(): array
    {
        $entries = [];
        foreach (array_keys(self::DEFAULTS) as $name) {
            $entries[$name] = $this->entry($name);
        }

        return $entries;
    }

    /** @return array{limit:int,interval:string} */
    public function entry(string $name): array
    {
        [$limit, $interval] = self::DEFAULTS[$name] ?? throw new InvalidInput(
            'security.invalid_limit',
            failureKind: FailureKind::Unavailable,
            failureCode: 'security.unavailable',
        );

        return ['limit' => $this->overrides[$name] ?? $limit, 'interval' => $interval];
    }
}
