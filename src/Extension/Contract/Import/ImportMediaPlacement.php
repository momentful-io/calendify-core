<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Import;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Media\Value\Crop;
use Calendify\Core\Api\Value\Identity;

/** One explicit source placement or removal; omitted slots remain untouched. */
final readonly class ImportMediaPlacement
{
    public function __construct(
        public string $slot,
        public string $locale,
        public ?Identity $asset = null,
        public ?string $assetVersion = null,
        public ?string $alt = null,
        public ?string $caption = null,
        public ?Crop $crop = null,
    ) {
        if ((null === $asset) !== (null === $assetVersion)
            || (null !== $assetVersion && !preg_match('/\A[1-9][0-9]{0,19}\z/', $assetVersion))
            || (null === $asset && (null !== $alt || null !== $caption || null !== $crop))) {
            throw new InvalidInput('media.invalid_use');
        }
    }

    /** The current asset version is a precondition, not an authored media change.
     * @return array<mixed>
     */
    public function fingerprint(): array
    {
        return [
            $this->slot,
            strtolower($this->locale),
            null === $this->asset ? null : (string) $this->asset,
            $this->alt,
            $this->caption,
            null === $this->crop ? null : get_object_vars($this->crop),
        ];
    }
}
