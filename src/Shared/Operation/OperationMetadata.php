<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Operation;

use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;

/** Facts scoped to one Core operation; write deltas exist only inside its write transaction.
 * @internal
 */
final class OperationMetadata
{
    /** @var array<string,mixed>|null Read policy state, not a lock or source-cleanliness certificate. */
    public ?array $readFreshness = null;
    /** @var list<string>|null */
    public ?array $migrationVersions = null;
    /** @var array<string,mixed>|false|null */
    public array|false|null $installation = null;
    /** @var array<string,bool> Fixed Core foreign-key graph admission only. */
    public array $referenceSchemas = [];
    /** @var array<string,bool>|null At most 32 current shared-locked action/publisher grant proofs inside one atomic import. */
    public ?array $lockedGrantProofs = null;
    /** @var array<string,string> Affected collection identities, deduplicated before commit. */
    public array $classificationChanges = [];
    /** @var array<string,array{ids:list<string>,guards:array<string,string>,direct:bool,fixed:bool,rules:bool,workRows?:int,temporalBounds?:array{native:bool,relative:bool,other:bool,recurrenceDays:?int}}> Validated write deltas; any other source invalidation discards them. */
    public array $classificationDeltas = [];
    /** @var array<string,array{metadata:array<string,mixed>,document:array<string,mixed>,contents:array<string,string>,whole:bool,cacheOnly:bool}> */
    public array $candidateChanges = [];
    /** @var array<string,true> Producers suppress only their own recursive cache callbacks. */
    public array $candidateProducing = [];
    /** @var array<string,ReadWindow> Missing authorized read roots, advanced after the read ends. */
    public array $candidateRecovery = [];
}
