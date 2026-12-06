<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Json;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Opis\JsonSchema\Resolvers\SchemaResolver;
use Opis\JsonSchema\Validator;
use SensitiveParameter;
use stdClass;

/** Installed trusted schemas only. No network/file URI resolvers are configured.
 * @internal
 */
final class PayloadValidator
{
    private readonly Validator $validator;
    private readonly StrictJson $json;
    /** @var array<string, true> */
    private array $installed = [];
    /** @var array<string, list<string>> */
    private readonly array $metadataSchemas;
    /** @var array<string, array{string,string}> Successful literal bytes under this immutable schema catalogue. */
    private array $validated = [];
    private int $validatedBytes = 0;

    /**
     * @param iterable<string> $documents JSON Schema documents from installed packages, never client schemas
     * @param array<string, list<string>> $metadataSchemas Owner-to-schema bindings compiled from installed descriptors
     */
    public function __construct(iterable $documents, array $metadataSchemas = [])
    {
        $this->json = new StrictJson();
        $this->metadataSchemas = $metadataSchemas;
        $resolver = new SchemaResolver();
        foreach ($documents as $document) {
            $schema = $this->json->decode($document);
            if (!$schema instanceof stdClass || !isset($schema->{'$id'}) || !\is_string($schema->{'$id'})) {
                throw new InvalidInput('schema.invalid');
            }
            $uri = $schema->{'$id'};
            if (!str_starts_with($uri, 'urn:') || isset($this->installed[$uri])) {
                throw new InvalidInput('schema.duplicate_or_invalid_id');
            }
            $resolver->registerRaw($schema, $uri);
            $this->installed[$uri] = true;
        }
        $this->validator = (new Validator())->setResolver($resolver);
    }

    public function supports(string $schema): bool
    {
        return isset($this->installed[$schema]);
    }

    /**
     * The expected selector comes from Core's field/type descriptor, not request authority.
     * Return original bytes; validation never rewrites absent/null/empty values.
     */
    public function validate(#[SensitiveParameter] string $raw, string $expectedSchema): string
    {
        if (!isset($this->installed[$expectedSchema])) {
            throw new OperationFailed('payload.unsupported');
        }
        $key = \strlen($raw) <= 4096 ? hash('sha256', $expectedSchema . "\0" . $raw, true) : null;
        if (null !== $key && ($this->validated[$key] ?? null) === [$expectedSchema, $raw]) {
            return $raw;
        }
        $value = $this->json->decode($raw);
        if (!$value instanceof stdClass || !isset($value->schema) || $value->schema !== $expectedSchema) {
            throw new InvalidInput('payload.wrong_selector', fields: ['payload.schema']);
        }
        if (!$this->validator->validate($value, $expectedSchema)->isValid()) {
            throw new InvalidInput('payload.invalid', fields: ['payload']);
        }
        $this->validateMetadata($value);
        $this->remember($key, $expectedSchema, $raw);

        return $raw;
    }

    private function validateMetadata(stdClass $value): void
    {
        if (!isset($value->data) || !$value->data instanceof stdClass || !isset($value->data->extensions)) {
            return;
        }
        if (!$value->data->extensions instanceof stdClass) {
            throw new InvalidInput('payload.invalid_metadata', fields: ['payload.data.extensions']);
        }
        foreach (get_object_vars($value->data->extensions) as $owner => $segment) {
            $this->validateMetadataSegment($owner, $segment);
        }
    }

    private function validateMetadataSegment(string $owner, mixed $segment): void
    {
        if (!$segment instanceof stdClass || !isset($segment->schema) || !\is_string($segment->schema)
            || !\in_array($segment->schema, $this->metadataSchemas[$owner] ?? [], true)) {
            throw new OperationFailed('payload.unsupported_metadata');
        }
        $this->validate(json_encode($segment, \JSON_THROW_ON_ERROR), $segment->schema);
    }

    private function remember(?string $key, string $expectedSchema, string $raw): void
    {
        // Bounded pure-schema reuse, never contextual type validation or an authorization verdict.
        // Compare the actual schema/bytes as well as the digest; another catalogue has its own map.
        // Cover an ordinary import unit; the existing 256KiB literal-byte ceiling still applies.
        $bytes = \strlen($expectedSchema) + \strlen($raw) + 32;
        if (null !== $key && \count($this->validated) < 1024 && $this->validatedBytes + $bytes <= 262144) {
            $this->validated[$key] = [$expectedSchema, $raw];
            $this->validatedBytes += $bytes;
        }
    }
}
