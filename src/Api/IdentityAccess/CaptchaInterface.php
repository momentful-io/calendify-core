<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess;

use Calendify\Core\Api\IdentityAccess\Value\Credential\CaptchaPurpose;

/** Issue and verify a human challenge bound to its declared authentication purpose and client address. */
interface CaptchaInterface
{
    public function required(CaptchaPurpose $purpose): bool;

    public function issue(
        CaptchaPurpose $purpose,
        Value\Network\ClientAddress $address,
        string $locale = 'en',
    ): Dto\CaptchaChallenge;

    /** @return array{bytes:string,type:string}|null Unknown/expired/foreign resources stay opaque. */
    public function media(string $challenge, Value\Network\ClientAddress $address): ?array;

    public function verify(
        CaptchaPurpose $purpose,
        ?Dto\CaptchaAnswer $answer,
        Value\Network\ClientAddress $address,
    ): void;
}
