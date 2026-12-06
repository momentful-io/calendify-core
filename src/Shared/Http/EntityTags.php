<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Http;

use Calendify\Core\Api\IdentityAccess\Dto\AccountRevision;
use Calendify\Core\Api\Publishing\Dto\PublicationRevision;
use Calendify\Core\Api\Value\Identity;
use LogicException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Aggregate write conditions and representation-aware conditional read validators. */
final class EntityTags
{
    /** One write condition per aggregate, independent of edited fields or transport format. */
    public static function tag(PublicationRevision|AccountRevision $state): string
    {
        $kind = $state instanceof AccountRevision ? 'account' : 'publication';

        return self::aggregateTag($kind, $state->id, $state->version);
    }

    public static function aggregateTag(string $kind, Identity $id, string $version): string
    {
        if (!in_array($kind, ['publication', 'publisher', 'media', 'account', 'category', 'location', 'person'], true)
            || !preg_match('/\A[1-9][0-9]{0,19}\z/', $version)) {
            throw new LogicException('api.invalid_aggregate_state');
        }

        return '"calendify-aggregate.' . $kind . '.' . $id . '.' . $version . '"';
    }

    /** Bind a read validator to its negotiated representation while retaining the aggregate revision. */
    public static function readTag(string $aggregateTag, string $contentType, string $body): string
    {
        return substr($aggregateTag, 0, -1) . '.read.' . hash('sha256', $contentType . "\0" . $body) . '"';
    }

    /** Extract only the aggregate revision from a write or read token; Core owns current authority/CAS. */
    public static function expectedVersion(?string $header, string $kind, Identity $id): string
    {
        if (null === $header) {
            throw new HttpException(428, 'write.precondition_required');
        }
        if (strlen($header) > 4096) {
            throw new HttpException(431, 'request.headers_too_large');
        }
        $tags = self::tags($header);
        if (1 !== count($tags)) {
            throw new HttpException(412, 'write.precondition_failed');
        }
        if (!preg_match(
            '/\A"calendify-aggregate\.' . preg_quote($kind, '/') . '\.' . preg_quote((string) $id, '/')
            . '\.([1-9][0-9]{0,19})(?:\.read\.[a-f0-9]{64})?"\z/',
            $tags[0],
            $matches,
        )) {
            throw new HttpException(412, 'write.precondition_failed');
        }

        return $matches[1];
    }

    /** @return list<string> */
    private static function tags(string $header): array
    {
        if (\strlen($header) > 4096) {
            throw new HttpException(431, 'request.headers_too_large');
        }
        $header = trim($header, " \t");
        if ('*' === $header) {
            return ['*'];
        }
        $tag = '(?:W/)?"[\x21\x23-\x7e\x80-\xff]*"';
        if (!preg_match('~\A' . $tag . '(?:[ \t]*,[ \t]*' . $tag . ')*\z~', $header)) {
            throw new HttpException(400, 'request.invalid_precondition');
        }
        preg_match_all('~' . $tag . '~', $header, $matches);
        if (\count($matches[0]) > 16) {
            throw new HttpException(431, 'request.headers_too_large');
        }

        return $matches[0];
    }

    public static function matches(string $header, string $currentTag, bool $weak = false): bool
    {
        $tags = self::tags($header);
        if (['*'] === $tags) {
            return true;
        }
        foreach ($tags as $tag) {
            if (($weak && str_starts_with($tag, 'W/') ? substr($tag, 2) : $tag) === $currentTag) {
                return true;
            }
        }

        return false;
    }
}
