<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Shared;

use Symfony\Component\HttpFoundation\Response;

final class HostPlainController
{
    public function __invoke(): Response
    {
        return new Response(
            'Host plain response',
            200,
            ['X-Host' => 'preserved', 'Cache-Control' => 'public, max-age=345'],
        );
    }
}
