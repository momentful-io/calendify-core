<?php

declare(strict_types=1);

namespace Calendify\Core\Integration\Http;

use Calendify\Core\Api\Media\Dto\MediaBytes;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Authorized bytes only; private originals are attachments, derivatives are safe raster images. */
final class MediaResponse
{
    public static function from(?MediaBytes $bytes, bool $attachment = false): Response
    {
        if (null === $bytes) {
            throw new HttpException(404, 'resource.not_found');
        }

        return new Response($bytes->content(), headers: [
            'Content-Type' => $bytes->mime,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => $attachment ? 'attachment; filename="original.bin"' : 'inline',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }
}
