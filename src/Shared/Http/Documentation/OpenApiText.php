<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Http\Documentation;

use Calendify\Core\Api\Temporal\Configuration\ReadLimits;
use LogicException;

/** English documentation text of the shared OpenAPI building blocks; operation-specific text is on the resources. @internal */
final class OpenApiText
{
    /** @var array<string,array<string,string>> */
    private array $features = [];

    public function __construct(private readonly ReadLimits $readLimits = new ReadLimits()) {}

    public function get(string $key): string
    {
        [$feature, $entry] = explode('.', $key, 2);
        if (!isset($this->features[$feature])) {
            if (!preg_match('/\A[a-z-]+\z/', $feature)) {
                throw new LogicException('openapi.invalid_documentation_feature');
            }
            /** @var array<string,string> $text Trusted shipped feature resource. */
            $text = json_decode(
                (string) file_get_contents(
                    \dirname(__DIR__, 4) . '/resources/openapi/descriptions/' . $feature . '.json',
                ),
                true,
                flags: \JSON_THROW_ON_ERROR,
            );
            $this->features[$feature] = $text;
        }

        return $this->resolve($this->features[$feature][$entry] ?? throw new LogicException('openapi.documentation_missing'));
    }

    /** Insert the configured read limits into documentation text. */
    public function resolve(string $text): string
    {
        return str_replace(
            ['%max_window_days%', '%default_window_days%'],
            [(string) $this->readLimits->maxWindowDays, (string) $this->readLimits->defaultWindowDays],
            $text,
        );
    }
}
