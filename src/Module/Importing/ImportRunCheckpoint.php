<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Operations\Dto\ImportPlan;
use Calendify\Core\Shared\Json\PayloadValidator;

/** Fixed-size Core control state. Input bodies/complete manifests remain with acquisition.
 * @internal
 */
final readonly class ImportRunCheckpoint
{
    /**
     * @param array{importerKey: string, formatVersion: int, manifestHash: string, normalizationHash: string,
     * initialSourceVersion: string, sourceVersion: string, nextGraph: int, graphCount: int,
     * inputComplete: bool, continuation: ?string,warnings?:list<string>} $data
     */
    private function __construct(public array $data)
    {
        if ($data['nextGraph'] > $data['graphCount'] || $data['inputComplete'] !== (null === $data['continuation'])) {
            throw new OperationFailed('import.invalid_checkpoint');
        }
        foreach (['initialSourceVersion', 'sourceVersion'] as $field) {
            self::requireVersion($data[$field]);
        }
        $initial = $data['initialSourceVersion'];
        $current = $data['sourceVersion'];
        if (\strlen($current) < \strlen($initial)
            || (\strlen($current) === \strlen($initial)
                && strcmp(
                    $current,
                    $initial,
                ) < 0)) {
            throw new OperationFailed('import.invalid_checkpoint');
        }
    }

    private static function requireVersion(string $version): void
    {
        if (!preg_match('/\A[1-9][0-9]{0,19}\z/', $version)
            || (20 === \strlen($version)
                && strcmp(
                    $version,
                    '18446744073709551615',
                ) > 0)) {
            throw new OperationFailed('import.invalid_checkpoint');
        }
    }

    public static function initial(string $format, ImportPlan $plan, string $version): self
    {
        $data = [
            'importerKey' => $format,
            'formatVersion' => 1,
            'manifestHash' => bin2hex($plan->manifestHash),
            'normalizationHash' => bin2hex($plan->normalizationHash),
            'initialSourceVersion' => $version,
            'sourceVersion' => $version,
            'nextGraph' => 0,
            'graphCount' => \count($plan->batch->graphs),
            'inputComplete' => $plan->batch->complete,
            'continuation' => $plan->batch->continuation,
        ];

        return self::decode(
            json_encode(['schema' => 'urn:calendify:payload:import-checkpoint:1', 'data' => $data],
                \JSON_THROW_ON_ERROR,
            ),
        );
    }

    public static function decode(string $document): self
    {
        (new PayloadValidator(
            [(string) file_get_contents(\dirname(__DIR__, 3) . '/resources/schema/import-checkpoint-1.schema.json')],
        ))->validate($document, 'urn:calendify:payload:import-checkpoint:1');
        /** @var array{data: array{importerKey: string, formatVersion: int, manifestHash: string, normalizationHash: string, initialSourceVersion: string, sourceVersion: string, nextGraph: int, graphCount: int, inputComplete: bool, continuation: ?string,warnings?:list<string>}} $value */
        $value = json_decode($document, true, 16, \JSON_THROW_ON_ERROR);

        return new self($value['data']);
    }

    public function encode(): string
    {
        return json_encode(['schema' => 'urn:calendify:payload:import-checkpoint:1', 'data' => $this->data],
            \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
    }

    /** @param list<string> $warnings */
    public function advanced(string $sourceVersion, array $warnings = [], int $graphs = 1): self
    {
        if ($graphs < 1 || $graphs > $this->data['graphCount'] - $this->data['nextGraph']) {
            throw new OperationFailed('import.invalid_checkpoint');
        }
        $data = $this->data;
        if ([] !== $warnings) {
            $data['warnings'] = array_values(array_unique([...($data['warnings'] ?? []), ...$warnings]));
        }
        $data['nextGraph'] += $graphs;
        $data['sourceVersion'] = $sourceVersion;

        return new self($data);
    }

    public function withSourceVersion(string $sourceVersion): self
    {
        $data = $this->data;
        $data['sourceVersion'] = $sourceVersion;

        return new self($data);
    }

    public function requirePlan(string $format, ImportPlan $plan): void
    {
        if ($this->data['graphCount'] !== \count($plan->batch->graphs)
            || $this->data['inputComplete'] !== $plan->batch->complete
            || $this->data['continuation'] !== $plan->batch->continuation) {
            throw new OperationFailed('import.invalid_checkpoint');
        }
        if ($this->data['importerKey'] !== $format
            || !hash_equals(
                $this->data['manifestHash'],
                bin2hex($plan->manifestHash),
            )) {
            throw new OperationFailed('import.manifest_changed');
        }
        if (!hash_equals($this->data['normalizationHash'], bin2hex($plan->normalizationHash))) {
            throw new OperationFailed('import.normalization_changed');
        }
    }

    /** @param array<string, mixed> $source */
    public function requireCurrentSource(array $source): void
    {
        if ($this->data['sourceVersion'] !== (string) $source['version']) {
            throw new OperationFailed('import.source_changed');
        }
    }
}
