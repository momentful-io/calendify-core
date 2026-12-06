<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Persistence;

use DomainException;

/** Internal post-rollback recovery request; IDs never enter a public error. @internal */
final class SearchDocumentsUnavailable extends DomainException
{
    /** @param non-empty-list<string> $publications */
    public function __construct(public readonly array $publications, public readonly bool $titlesOnly = false)
    {
        parent::__construct('evaluation.incomplete');
    }
}
