<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Persistence\Connection;

use LogicException;

/** Scalar traffic and exact row encoding without a repeated associative field-name copy.
 * @internal
 */
final class CompactReadRow
{
    public const string PUBLICATION = 'p.id,p.public_uuid,p.publisher_id,p.kind,p.type_key,p.visibility,p.state,p.moderation_state,p.default_locale,p.version,p.access_version';

    /** @var list<string>|null */
    private ?array $columns = null;
    private string $layout = '';

    /**
     * @param array<string, mixed> $row Every current selected column, including nullable/binary values
     * @param list<string> $dependencies Ordered additional current guards/versions
     */
    public function hash(array $row, array $dependencies): string
    {
        $columns = array_keys($row);
        if ($columns !== $this->columns) {
            $encoded = json_encode($columns, \JSON_THROW_ON_ERROR);
            $this->columns = $columns;
            $this->layout = hash('sha256', $encoded, true);
        }
        foreach ($row as $value) {
            if (null !== $value && !\is_scalar($value)) {
                throw new LogicException('reader.non_scalar_row');
            }
        }
        $bytes = "captured-scalar-row/1\0" . $this->layout . serialize([array_values($row), $dependencies]);

        return hash('sha256', $bytes, true);
    }
}
