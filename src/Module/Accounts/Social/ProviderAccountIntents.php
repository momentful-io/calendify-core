<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Social;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderReauthenticationToken;
use Calendify\Core\Api\IdentityAccess\Value\Social\SocialFlow;
use Calendify\Core\Module\Accounts\Payload\ProviderLinkPayload;
use Calendify\Core\Module\Accounts\Payload\ProviderProofPayload;
use Calendify\Core\Module\Accounts\Persistence\ProviderProofQueries;
use Calendify\Core\Shared\Json\StrictJson;
use SensitiveParameter;
use stdClass;

/** Private dispatch metadata only. Each completion repeats its independent current intent guards. @internal */
final readonly class ProviderAccountIntents
{
    public function __construct(private ProviderProofQueries $providerProofQueries) {}

    public function flow(#[SensitiveParameter] string $wire): SocialFlow
    {
        $row = $this->providerProofQueries->candidate(ProviderReauthenticationToken::parse($wire));
        if (false === $row) {
            throw new OperationFailed(
                'social.invalid_state',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
        $payload = (string) $row['payload'];
        $root = (new StrictJson(maxBytes: 4096))->decode($payload);
        $schema = $root instanceof stdClass ? ($root->schema ?? null) : null;
        if (ProviderProofPayload::SCHEMA === $schema) {
            ProviderProofPayload::decode($payload);

            return SocialFlow::AccountProof;
        }
        if (ProviderLinkPayload::SCHEMA === $schema) {
            ProviderLinkPayload::decode($payload);

            return SocialFlow::AccountLink;
        }
        throw new OperationFailed(
            'social.invalid_state',
            failureKind: FailureKind::Authentication,
            failureCode: 'authentication.invalid',
        );
    }
}
