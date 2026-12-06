<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media;

use Calendify\Core\Api\Exception\EnvironmentFailure;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Media\Value\Crop;
use Calendify\Core\Api\Media\Value\RequiredAttribution;
use Calendify\Core\Api\Media\Value\RightsDeclaration;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Json\PayloadValidator;
use Calendify\Core\Shared\Json\StrictJson;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use SensitiveParameter;
use stdClass;

/** Validate installed media schemas. Unknown stored selectors are never silently rewritten.
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class MediaPayloads
{
    private PayloadValidator $validator;

    public function __construct()
    {
        $documents = [];
        foreach (['media-rights', 'media-provenance', 'media-crop'] as $name) {
            $document = @file_get_contents(\dirname(__DIR__, 3) . '/resources/schema/' . $name . '-1.schema.json');
            if (false === $document) {
                throw new EnvironmentFailure('media.schema_unavailable');
            }
            $documents[] = $document;
        }
        $this->validator = new PayloadValidator($documents);
    }

    public function encodeRights(RightsDeclaration $rights, Identity $actor, DateTimeImmutable $now): string
    {
        $data = [
            'status' => $rights->status,
            'license' => $rights->license,
            'rightsHolder' => $rights->rightsHolder,
            'usageNotes' => $rights->usageNotes,
        ];
        if ('cleared' === $rights->status) {
            $data += [
                'confirmedBy' => (string) $actor,
                'confirmedAt' => $now
                    ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
            ];
        }

        return $this->encode('media-rights', $data);
    }

    /** @param array<string,mixed> $data */
    private function encode(string $kind, array $data): string
    {
        $schema = 'urn:calendify:payload:' . $kind . ':1';

        return $this->validator->validate(json_encode(['schema' => $schema, 'data' => $data], \JSON_THROW_ON_ERROR),
            $schema);
    }

    /** Remove only this subject's personal verification reference; retain declared usage rights/credits.
     * The coordinator supplies confirmed erasure authority, never an ordinary media edit permission.
     */
    public function eraseConfirmer(#[SensitiveParameter] string $raw, Identity $account): string
    {
        $this->rights($raw);
        $data = $this->data($raw, 'media-rights');
        if (($data->confirmedBy ?? null) !== (string) $account) {
            return $raw;
        }
        unset($data->confirmedBy);

        return $this->encode('media-rights', get_object_vars($data));
    }

    public function rights(#[SensitiveParameter] string $raw): RightsDeclaration
    {
        $data = $this->data($raw, 'media-rights');

        try {
            return new RightsDeclaration(
                (string) $data->status,
                (string) ($data->license ?? ''),
                (string) ($data->rightsHolder ?? ''),
                (string) ($data->usageNotes ?? ''),
            );
        } catch (InvalidArgumentException) {
            throw new OperationFailed('media.unsupported_payload');
        }
    }

    private function data(#[SensitiveParameter] string $raw, string $kind): stdClass
    {
        try {
            $this->validator->validate($raw, 'urn:calendify:payload:' . $kind . ':1');
        } catch (InvalidArgumentException|DomainException) {
            throw new OperationFailed('media.unsupported_payload');
        }
        $value = (new StrictJson())->decode($raw);
        if (!$value instanceof stdClass || !($value->data ?? null) instanceof stdClass) {
            throw new OperationFailed('media.unsupported_payload');
        }

        return $value->data;
    }

    public function uploadProvenance(): string
    {
        return $this->encode('media-provenance', ['sourceKind' => 'upload']);
    }

    /** Ordinary uploads have no separate personal provenance payload. Rich imported/extension
     * provenance needs an explicit attribution/privacy disposition before this bounded worker
     * may erase its uploader; silently dropping or retaining unknown personal fields is unsafe.
     */
    public function assertOriginalErasureProvenance(#[SensitiveParameter] string $raw): void
    {
        try {
            $data = $this->provenance($raw);
        } catch (DomainException $failure) {
            if ('media.provenance_extension_reconciliation_required' === $failure->getMessage()) {
                throw new OperationFailed('erasure.provenance_reconciliation_required');
            }
            throw $failure;
        }
        if ($this->hasExtensions($data)
            || (true !== ($data->reviewedAttribution ?? false)
                && (isset($data->creator)
                    || isset($data->sourceUrl)))) {
            throw new OperationFailed('erasure.provenance_reconciliation_required');
        }
        if (true === ($data->reviewedAttribution ?? false)) {
            new RequiredAttribution(
                (string) ($data->creator ?? ''),
                (string) ($data->sourceUrl ?? ''),
                (string) ($data->originalLicenseCode ?? ''),
            );
        }
    }

    private function provenance(#[SensitiveParameter] string $raw): stdClass
    {
        try {
            $value = (new StrictJson(32768))->decode($raw);
        } catch (InvalidArgumentException) {
            throw new OperationFailed('media.unsupported_payload');
        }
        $schema = $value instanceof stdClass ? ($value->schema ?? null) : null;
        if ('urn:calendify:payload:media-provenance:1' !== $schema) {
            throw new OperationFailed('media.unsupported_payload');
        }
        if (($value->data ?? null) instanceof stdClass && ($value->data->extensions ?? null) instanceof stdClass
            && $this->hasExtensions($value->data)) {
            // No extension metadata owner is installed in this Core-only codec. Refusal is not
            // structural/semantic validation, authorization, or permission to rewrite it.
            throw new OperationFailed('media.provenance_extension_reconciliation_required');
        }

        return $this->data($raw, 'media-provenance');
    }

    private function hasExtensions(stdClass $data): bool
    {
        return isset($data->extensions) && [] !== get_object_vars($data->extensions);
    }

    /** @return array{sourceKind:string,creator:string,sourceUrl:string,originalLicenseCode:string,reviewed:bool,mayDeclare:bool} */
    public function attributionReview(#[SensitiveParameter] string $raw): array
    {
        try {
            $data = $this->provenance($raw);
        } catch (DomainException $failure) {
            if ('media.provenance_extension_reconciliation_required' !== $failure->getMessage()) {
                throw $failure;
            }

            // Explain the refusal without interpreting or exposing any unvalidated segment.
            return [
                'sourceKind' => 'unavailable',
                'creator' => '',
                'sourceUrl' => '',
                'originalLicenseCode' => '',
                'reviewed' => false,
                'mayDeclare' => false,
            ];
        }

        return [
            'sourceKind' => (string) $data->sourceKind,
            'creator' => (string) ($data->creator ?? ''),
            'sourceUrl' => (string) ($data->sourceUrl ?? ''),
            'originalLicenseCode' => (string) ($data->originalLicenseCode ?? ''),
            'reviewed' => true === ($data->reviewedAttribution ?? false),
            'mayDeclare' => !$this->hasExtensions($data),
        ];
    }

    public function declareAttribution(#[SensitiveParameter] string $raw, string $creator, string $sourceUrl): string
    {
        $data = $this->provenance($raw);
        if ($this->hasExtensions($data)) {
            throw new OperationFailed('media.provenance_extension_reconciliation_required');
        }
        // Source origin and original licence evidence are immutable in this operation.
        new RequiredAttribution($creator, $sourceUrl, (string) ($data->originalLicenseCode ?? ''));
        if (true === ($data->reviewedAttribution ?? false) && $creator === (string) ($data->creator ?? '')
            && $sourceUrl === (string) ($data->sourceUrl ?? '')) {
            return $raw;
        }
        if ('' === $creator) {
            unset($data->creator);
        } else {
            $data->creator = $creator;
        }
        if ('' === $sourceUrl) {
            unset($data->sourceUrl);
        } else {
            $data->sourceUrl = $sourceUrl;
        }
        $data->reviewedAttribution = true;

        return $this->encode('media-provenance', get_object_vars($data));
    }

    public function requiredAttribution(#[SensitiveParameter] string $raw): ?RequiredAttribution
    {
        $data = $this->provenance($raw);
        if (true !== ($data->reviewedAttribution ?? false) || $this->hasExtensions($data)) {
            return null;
        }

        return new RequiredAttribution(
            (string) ($data->creator ?? ''),
            (string) ($data->sourceUrl ?? ''),
            (string) ($data->originalLicenseCode ?? ''),
        );
    }

    public function crop(?string $raw): ?Crop
    {
        if (null === $raw) {
            return null;
        }
        $data = $this->data($raw, 'media-crop');

        return new Crop((int) $data->x, (int) $data->y, (int) $data->width, (int) $data->height);
    }

    public function encodeCrop(?Crop $crop): ?string
    {
        return null === $crop ? null : $this->encode('media-crop', get_object_vars($crop));
    }
}
