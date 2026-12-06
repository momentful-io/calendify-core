<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Operations;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Value\Identity;
use SensitiveParameter;

/** Privileged installation diagnostics, never an implicit public HTTP or private-content read grant. */
interface DiagnosticsInterface
{
    /** Trusted local/composition entry; reports serving admission without requiring serving to succeed.
     * @return array{status:string,code:string,elapsedMs:float,phpVersion:string,peakMemoryBytes:int}
     */
    public function health(): array;

    /** Current global administrator only; redacted file events in descending UUID order, with UUID continuation.
     * @return array{items:list<array{id:string,occurredAt:string,action:string,result:string,actor:?string,resource:?string,correlation:?string}>,next:?string,ignoredLines:int}
     */
    public function logs(
        AuthenticatedAccount $actor,
        ?Identity $after = null,
        int $limit = 100,
        ?string $action = null,
        ?string $result = null,
        ?string $channel = null,
    ): array;

    /** Explicit scheduled/CLI file retention; returns deleted day-file count. */
    public function pruneLogs(AuthenticatedAccount $actor): int;

    /** Counts authored publications, not expanded occurrences; no individual account/content data.
     * @return array{asOf:string,since:string,accounts:list<array<string,int|string>>,publications:list<array<string,int|string>>,dailyCreated:list<array<string,int|string>>}
     */
    public function statistics(AuthenticatedAccount $actor): array;

    /** Project an operator-supplied sanitized Symfony text-log tail, never raw messages/stacktraces.
     * @return array{items:list<array{occurredAt:?string,level:string,event:string,failureClass:?string,correlation:?string,status:?int}>,more:bool,recognizedRecords:int,ignoredLines:int}
     */
    public function errors(AuthenticatedAccount $actor, #[SensitiveParameter] string $input, int $limit = 100): array;
}
