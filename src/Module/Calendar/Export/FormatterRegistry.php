<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Export;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Extension\Contract\Export\AuthorizedExportSnapshot;
use Calendify\Core\Extension\Contract\Export\FormattedPublication;
use Calendify\Core\Extension\Contract\Export\PublicationFormatter;

/** Selects installed format plugins; supplied and external providers have identical registration rules. @internal */
final readonly class FormatterRegistry implements PublicationFormatter
{
    /** @var array<string,PublicationFormatter> */
    private array $providers;
    /** @var array<string,string> */
    private array $mediaTypes;

    /** @param iterable<PublicationFormatter> $formatters */
    public function __construct(iterable $formatters)
    {
        $providers = $mediaTypes = [];
        foreach ($formatters as $formatter) {
            foreach ($formatter->formats() as $key => $mediaType) {
                if (!preg_match('/\A[a-z][a-z0-9_.-]{0,63}\z/', $key)
                    || !preg_match(
                        '~\A[a-zA-Z0-9!#$&^_.+-]+/[a-zA-Z0-9!#$&^_.+-]+(?:;[^\r\n\x00]*)?\z~',
                        $mediaType,
                    )) {
                    throw new InvalidInput('export.invalid_format_descriptor');
                }
                if (isset($providers[$key])) {
                    throw new InvalidInput('export.duplicate_format');
                }
                $providers[$key] = $formatter;
                $mediaTypes[$key] = $mediaType;
            }
        }
        $this->providers = $providers;
        $this->mediaTypes = $mediaTypes;
    }

    public function formats(): array
    {
        return $this->mediaTypes;
    }

    public function format(AuthorizedExportSnapshot $snapshot, string $format): FormattedPublication
    {
        $provider = $this->providers[$format] ?? throw new OperationFailed(
            'export.provider_unavailable',
            failureKind: FailureKind::Unavailable,
            failureCode: 'capability.unavailable',
        );

        return $provider->format($snapshot, $format);
    }
}
