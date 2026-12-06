<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing\Http\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Operations\Importing\GraphsInterface;
use Calendify\Core\Api\Operations\Importing\SourcesInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Import\ImportGraph;
use Calendify\Core\Module\Importing\Http\ImportGraphDecoder;
use Calendify\Core\Module\Importing\Http\Resource\BulkImportInput;
use Calendify\Core\Module\Importing\Http\Resource\BulkImportResource;
use Calendify\Core\Shared\Http\ApiContext;
use Calendify\Core\Shared\Http\ApiErrors;
use Calendify\Core\Shared\Json\StrictJson;
use Psr\Log\LoggerInterface;
use Throwable;

/** Ordered independent complete units reuse Core source CAS/atomic graphs, never a transport transaction.
 * Explicit protocol/value, current Core operation and native serializer/error/log types share this adapter.
 *
 * @implements ProcessorInterface<mixed,BulkImportResource>
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class BulkImportProcessor implements ProcessorInterface
{
    public function __construct(
        private SourcesInterface $sources,
        private GraphsInterface $graphs,
        private ImportGraphDecoder $decoder,
        private ApiContext $context,
        private ApiErrors $errors,
        private LoggerInterface $logger,
    ) {}

    /** @SuppressWarnings("PHPMD.UnusedFormalParameter") */
    public function process(
        mixed $data,
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): BulkImportResource {
        if (!$data instanceof BulkImportInput || [] !== $this->context->request()->query->all()) {
            throw new InvalidInput('request.invalid');
        }
        $this->context->unconditional();
        $format = $this->context->request()->getContentTypeFormat() ?? 'json';
        $units = $this->units($data, $format);
        $actor = $this->context->actor(true);
        $source = Identity::fromString((string) ($uriVariables['id'] ?? ''));
        $current = $this->sources->current($actor, $source);
        if ($current->version !== $data->sourceVersion) {
            throw new OperationFailed(
                'write.precondition_failed',
                failureKind: FailureKind::Precondition,
                failureCode: 'write.precondition_failed',
            );
        }
        $request = $this->context->request();
        $request->attributes->set('_calendify_resource', (string) $source);
        /** @var object{units:list<object{graphs:list<mixed>}>}|null $raw Same closed units validated above; individual graph validation follows. */
        $raw = 'json' === $format ? (new StrictJson())->decode($request->getContent()) : null;
        $version = $data->sourceVersion;
        $results = [];
        $stop = false;
        foreach ($units as $index => $unit) {
            if ($stop) {
                $results[] = ['id' => $unit['id'], 'status' => 424, 'code' => 'bulk.not_attempted'];
                continue;
            }
            try {
                $graphs = $this->decodeUnit($unit['graphs'], $raw->units[$index] ?? null, $format);
                $write = $this->graphs->applyAtomic($actor, $source, $version, $graphs);
                $version = $write->sourceVersion;
                $results[] = [
                    'id' => $unit['id'],
                    'status' => 200,
                    'sourceVersion' => $version,
                    'items' => array_map(static fn($item): array
                        => [
                            'id' => (string) $item->id,
                            'version' => $item->version,
                            'changed' => $item->changed,
                            'warnings' => $item->warnings,
                        ], $write->items),
                ];
            } catch (Throwable $failure) {
                [$status, $code] = $this->errors->itemProblem($failure);
                $results[] = ['id' => $unit['id'], 'status' => $status, 'code' => $code];
                $stop = $this->stops($status, $code);
                if ($status >= 500) {
                    $this->logger->error('bulk.unit_failed', ['failure_class' => $failure::class]);
                }
            }
        }

        return new BulkImportResource((string) $source, $version, $results);
    }

    /** Validate unambiguous result IDs and bounds before the first effect.
     * @return non-empty-list<array{id:string,graphs:array<array-key,mixed>}>
     */
    private function units(BulkImportInput $input, string $format): array
    {
        $units = ImportGraphDecoder::items($input->units, $format);
        if (!preg_match('/\A[1-9][0-9]{0,19}\z/', $input->sourceVersion) || [] === $units
            || \count($units) > BulkImportInput::MAX_UNITS) {
            throw new InvalidInput('request.invalid');
        }
        $seen = [];
        $result = [];
        $total = 0;
        foreach ($units as $unit) {
            $unit = $this->unit($unit);
            if (isset($seen[$unit['id']])) {
                throw new InvalidInput('request.invalid');
            }
            $seen[$unit['id']] = true;
            $total += \count(ImportGraphDecoder::items($unit['graphs'], $format));
            if ($total > BulkImportInput::MAX_GRAPHS) {
                throw new InvalidInput('request.invalid');
            }
            $result[] = ['id' => $unit['id'], 'graphs' => $unit['graphs']];
        }

        return $result;
    }

    /** @return array{id:string,graphs:array<array-key,mixed>} */
    private function unit(mixed $unit): array
    {
        if (!\is_array($unit) || [] !== array_diff(array_keys($unit), ['id', 'graphs'])
            || !\is_string(
                $unit['id'] ?? null,
            )
            || !preg_match('/\A' . BulkImportInput::UNIT_KEY_PATTERN . '\z/', $unit['id'])
            || !\is_array($unit['graphs'] ?? null)) {
            throw new InvalidInput('request.invalid');
        }

        return ['id' => $unit['id'], 'graphs' => $unit['graphs']];
    }

    /** @param array<array-key,mixed> $input
     * @param object{graphs:list<mixed>}|null $original
     *
     * @return list<ImportGraph>
     */
    private function decodeUnit(array $input, ?object $original, string $format): array
    {
        $graphs = [];
        foreach (ImportGraphDecoder::items($input, $format) as $key => $graph) {
            $graphs[] = $this->decoder->decode($graph, $original->graphs[$key] ?? null, $format);
        }

        return $graphs;
    }

    /** An item-specific denial/unavailable type does not block another independent unit. */
    private function stops(int $status, string $code): bool
    {
        return \in_array($status, [401, 412, 429], true) || ($status >= 500 && 'capability.unavailable' !== $code);
    }
}
