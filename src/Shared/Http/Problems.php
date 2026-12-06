<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Http;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class Problems
{
    /** @param list<string> $fields */
    public function response(
        int $status,
        string $code,
        Request $request,
        array $fields = [],
        ?string $detail = null,
    ): JsonResponse {
        $correlation = $request->attributes->get('_calendify_correlation');
        if (!\is_string($correlation)) {
            $correlation = bin2hex(random_bytes(16));
            $request->attributes->set('_calendify_correlation', $correlation);
        }
        $body = [
            'type' => 'about:blank',
            'title' => Response::$statusTexts[$status] ?? 'Request failed',
            'status' => $status,
            'code' => $code,
            'correlationId' => $correlation,
        ];
        // Controlled presentation text only: never use Throwable::getMessage() here.
        $body['detail'] = $detail ?? match ($status) {
            400, 422 => 'The supplied values are invalid. Check the indicated fields and try again.',
            401 => 'Sign in again before continuing.',
            403 => 'You do not have permission to perform this operation.',
            404 => 'The requested resource is unavailable.',
            409 => 'The operation conflicts with the current state. Reload it before trying again.',
            412 => 'The resource has changed. Reload it before submitting your changes again.',
            413 => 'The request exceeds the supported size. Submit a smaller request.',
            428 => 'Reload the resource and send its current version with your changes.',
            429 => 'Too many requests. Wait before trying again.',
            503 => 'The operation is temporarily unavailable. Try again later.',
            default => 'The request could not be completed.',
        };
        if (\in_array($status, [400, 403, 422], true)) {
            $fields = array_values(
                array_unique(
                    array_filter(
                        $fields,
                        static fn(string $field): bool => 1 === preg_match(
                            '/\A[a-zA-Z][a-zA-Z0-9_.\[\]-]{0,127}\z/',
                            $field,
                        ),
                    ),
                ),
            );
            if ([] !== $fields) {
                $body['fields'] = $fields;
            }
        }
        $response = new JsonResponse($body, $status);
        $response->headers->set('Content-Type', 'application/problem+json');
        $response->headers->set('Cache-Control', 'private, no-store');
        if (401 === $status) {
            $response->headers->set('WWW-Authenticate', 'Bearer');
        }

        return $response;
    }
}
