<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Http\Documentation;

use ApiPlatform\OpenApi\Model\MediaType;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Response;
use ArrayObject;
use Calendify\Core\Extension\Builtin\Type\CalendarType;
use Calendify\Core\Extension\Builtin\Type\EventType;
use LogicException;
use stdClass;

/** Invented integration examples augment generated schemas, never runtime defaults. */
final class WorkflowExamples
{
    private const string PUBLISHER = '00000000-0000-4000-8000-000000000001';
    private const string ENTRY = '00000000-0000-4000-8000-000000000002';
    private const string COLLECTION = '00000000-0000-4000-8000-000000000003';

    public static function apply(Operation $operation, string $example): Operation
    {
        $sample = self::sample($example);
        $body = $operation->getRequestBody();
        if (null === $body) {
            return $operation;
        }
        [$input, $status, $output] = $sample;
        $operation = $operation->withRequestBody($body->withContent(self::content($body->getContent(), $input)));
        $responses = $operation->getResponses() ?? [];
        $response = $responses[$status] ?? null;
        if ($response instanceof Response) {
            $responses[$status] = $response->withContent(self::content($response->getContent(), $output));
            $operation = $operation->withResponses($responses);
        }

        return $operation;
    }

    /** @return array{array<string,mixed>,int,array<string,mixed>} */
    private static function sample(string $example): array
    {
        return match ($example) {
            'entry_creation' => self::creation(true),
            'collection_creation' => self::creation(false),
            'entry_update', 'collection_update' => [
                [
                    'title' => 'Community meeting - updated',
                    'summary' => null,
                ],
                200,
                ['id' => 'entry_update' === $example ? self::ENTRY : self::COLLECTION, 'version' => '2'],
            ],
            'membership_creation' => [
                [
                    'requestId' => '00000000-0000-4000-8000-000000000004',
                    'child' => self::ENTRY,
                    'position' => 0,
                ],
                201,
                ['id' => '00000000-0000-4000-8000-000000000004', 'collectionVersion' => '2', 'contentVersion' => null],
            ],
            default => throw new LogicException('openapi.unknown_example'),
        };
    }

    /** @return array{array<string,mixed>,int,array<string,mixed>} */
    private static function creation(bool $entry): array
    {
        $input = [
            'publisher' => self::PUBLISHER,
            'type' => $entry ? EventType::KEY : CalendarType::KEY,
            'locale' => 'en',
            'title' => $entry ? 'Community meeting' : 'Community calendar',
            'slug' => $entry ? 'community-meeting' : 'community-calendar',
            'payload' => [
                'schema' => $entry ? 'urn:calendify:payload:content-event:1'
                    : 'urn:calendify:payload:collection-calendar:1',
                'data' => new stdClass(),
            ],
            'visibility' => 'public',
            'state' => 'published',
        ];
        if ($entry) {
            $input['time'] = ['shape' => 'date', 'startDate' => '2026-11-03'];
        }

        return [$input, 201, ['id' => $entry ? self::ENTRY : self::COLLECTION, 'version' => '1']];
    }

    /** @param ArrayObject<string,mixed>|null $content
     * @param array<string,mixed> $example
     *
     * @return ArrayObject<string,mixed>
     */
    private static function content(?ArrayObject $content, array $example): ArrayObject
    {
        $result = clone($content ?? new ArrayObject());
        foreach ($result as $format => $definition) {
            if (\in_array($format, ['application/json', 'application/merge-patch+json'], true)
                && $definition instanceof MediaType) {
                $result[$format] = $definition->withExample($example);
            }
        }

        return $result;
    }
}
