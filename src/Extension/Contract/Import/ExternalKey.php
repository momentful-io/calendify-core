<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Import;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Value\Identity;

/** Full typed source key; mutable labels/URLs are not implicitly adopted as aliases. */
final readonly class ExternalKey
{
    public const string ENTITY_PATTERN = '[a-z][a-z0-9_.:-]{0,63}';
    public const int MAX_IDENTIFIER_LENGTH = 512;
    public const int MAX_SCOPE_PARTS = 16;
    public const int MAX_SCOPE_PART_LENGTH = 255;

    /** @var list<string> */
    public array $scope;

    /** @param array<array-key, mixed> $scope Ordered technical scope components */
    public function __construct(public string $entity, public string $externalId, array $scope = [])
    {
        if (!preg_match('/\A' . self::ENTITY_PATTERN . '\z/', $entity) || '' === $externalId
            || !mb_check_encoding(
                $externalId,
                'UTF-8',
            )
            || mb_strlen($externalId, 'UTF-8') > self::MAX_IDENTIFIER_LENGTH) {
            throw new InvalidInput('import.invalid_identity');
        }
        $this->scope = $this->validateScope($scope);
    }

    /**
     * @param array<array-key, mixed> $scope
     *
     * @return list<string>
     */
    private function validateScope(array $scope): array
    {
        if (!array_is_list($scope) || \count($scope) > self::MAX_SCOPE_PARTS) {
            throw new InvalidInput('import.invalid_identity');
        }
        foreach ($scope as $part) {
            if (!\is_string($part) || '' === $part || !mb_check_encoding($part, 'UTF-8')
                || mb_strlen($part, 'UTF-8') > self::MAX_SCOPE_PART_LENGTH) {
                throw new InvalidInput('import.invalid_identity');
            }
        }

        return $scope;
    }

    public function hash(Identity $source): string
    {
        return hash(
            'sha256',
            json_encode(
                $this->tuple($source),
                \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE,
            ),
            true,
        );
    }

    /** @return list<string|list<string>> */
    public function tuple(Identity $source): array
    {
        return [] === $this->scope
            ? [(string) $source, $this->entity, $this->externalId]
            : [
                (string) $source,
                $this->entity,
                $this->scope,
                $this->externalId,
            ];
    }

    public function document(Identity $source): string
    {
        return json_encode([
            'schema' => 'urn:calendify:payload:external-source-tuple:1',
            'data' => [
                'source' => (string) $source,
                'entityKind' => $this->entity,
                'scope' => $this->scope,
                'externalId' => $this->externalId,
            ],
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
    }

    public function initialTarget(Identity $source): Identity
    {
        $parts = [] === $this->scope
            ? [$this->entity, $this->externalId]
            : [
                $this->entity,
                'scope',
                (string) \count($this->scope),
                ...$this->scope,
                $this->externalId,
            ];

        return Identity::forSource($source, $parts);
    }
}
