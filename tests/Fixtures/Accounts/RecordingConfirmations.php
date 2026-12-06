<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Accounts;

use Calendify\Core\Api\IdentityAccess\Dto\ConfirmationMessage;
use Calendify\Core\Integration\Contract\IdentityAccess\ConfirmationDelivery;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use LogicException;
use RuntimeException;
use SensitiveParameter;

final class RecordingConfirmations implements ConfirmationDelivery
{
    /** @var list<ConfirmationMessage> */
    public array $messages = [];
    public bool $failNext = false;

    public function __construct(private readonly Connection $connection) {}

    public function send(#[SensitiveParameter] ConfirmationMessage $message): void
    {
        if ($this->connection->isTransactionActive()) {
            throw new LogicException('test.delivery_before_commit');
        }
        $independent = SyntheticDatabase::connect();
        $visible = $independent->fetchOne(
            'SELECT id FROM account_action WHERE public_uuid=?',
            [$message->token->selector->bytes()],
            [ParameterType::BINARY],
        );
        $independent->close();
        if (false === $visible) {
            throw new LogicException('test.delivery_not_committed');
        }
        if ($this->failNext) {
            $this->failNext = false;
            throw new RuntimeException('test.synthetic_sink_unavailable');
        }
        $this->messages[] = $message;
    }
}
