<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Value\Text;

use Calendify\Core\Api\Exception\InvalidInput;

/** An informational external link. Core never fetches it as a consequence of authoring. */
final readonly class PublicationWebsite
{
    public function __construct(public string $href)
    {
        if (\strlen($href) > 2048 || !mb_check_encoding($href, 'UTF-8') || preg_match('/[\x00-\x20\x7f]/', $href)
            || false === filter_var($href, \FILTER_VALIDATE_URL)
            || !\in_array(strtolower((string) parse_url($href, \PHP_URL_SCHEME)), ['https', 'http'], true)
            || null !== parse_url($href, \PHP_URL_USER)
            || null !== parse_url($href, \PHP_URL_PASS)) {
            throw new InvalidInput('publication.invalid_website');
        }
    }
}
