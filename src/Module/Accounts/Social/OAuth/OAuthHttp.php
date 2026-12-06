<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Social\OAuth;

use Calendify\Core\Shared\ProductMetadata;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\ResponseInterface;
use UnexpectedValueException;

/** Bounded HTTPS exchange; no redirects, remote assets, proxy discovery or unbounded body buffering. @internal */
final class OAuthHttp
{
    /**
     * @template TStack of HandlerStack
     *
     * @param TStack|null $handler Trusted transport override for controlled tests.
     */
    public static function client(?HandlerStack $handler = null): Client
    {
        $handler ??= HandlerStack::create();
        $handler->push(Middleware::mapResponse(self::bounded(...)), 'calendify.oauth.bounded');

        return new Client([
            'handler' => $handler,
            'timeout' => 5.0,
            'connect_timeout' => 2.0,
            'read_timeout' => 5.0,
            'allow_redirects' => false,
            'http_errors' => false,
            'verify' => true,
            'proxy' => '',
            'stream' => true,
            'headers' => ['Accept' => 'application/json', 'User-Agent' => ProductMetadata::userAgent()],
        ]);
    }

    private static function bounded(ResponseInterface $response): ResponseInterface
    {
        $body = $response->getBody();
        $bytes = '';
        try {
            while (true) {
                $chunk = $body->read(min(8192, 65537 - \strlen($bytes)));
                $bytes .= $chunk;
                if (\strlen($bytes) > 65536) {
                    throw new UnexpectedValueException('social.invalid_response');
                }
                if ('' === $chunk) {
                    if (!$body->eof()) {
                        throw new UnexpectedValueException('social.invalid_response');
                    }
                    break;
                }
            }
        } finally {
            $body->close();
        }

        return $response->withBody(Utils::streamFor($bytes));
    }
}
