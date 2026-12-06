<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Importing;

use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Import\BoundedDocument;
use Calendify\Core\Extension\Contract\Import\ImportBatch;
use Calendify\Core\Extension\Contract\Import\ImportGraph;
use Calendify\Core\Extension\Contract\Import\ImportPublication;

/** Invented typed graph input for protocol tests; no external source schema or conversion rules. */
final class InventedImportDocument
{
    public static function create(Identity $publisher, int $count = 3, bool $complete = true): BoundedDocument
    {
        $graphs = [];
        for ($index = 0; $index < $count; ++$index) {
            $graphs[] = new ImportGraph(
                new ImportPublication(
                    'note', 'node-' . $index,
                    new PublicationDraft(
                        $publisher,
                        'calendify.event',
                        'en',
                        'Invented node ' . $index,
                        'import-node-' . $index,
                        '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                        'public',
                        'published',
                        FixedTimeDefinition::date('2026-11-05'),
                    ),
                ),
            );
        }

        return new BoundedDocument(
            'invented-notes/' . $count . '/' . ($complete ? 'complete' : 'partial'),
            batch: new ImportBatch($graphs, $complete, $complete ? null : 'next-invented-page'),
        );
    }
}
