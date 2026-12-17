<?php

namespace Mibtech\FoundryBundle\Chat;

use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Mibtech\FoundryBundle\Chat\Entity\TokenSpend;
use Mibtech\FoundryBundle\Chat\Enum\ConversationMessageStatus;

final class AnswerOutcome
{
    private ConversationMessageStatus $status = ConversationMessageStatus::Failed;

    private ?string $errorCode = 'chat.provider_failed';

    /** @var list<array<string, mixed>> */
    private array $record = [];

    /** @var list<string> */
    private array $clientToolNames = [];

    private TokenSpend $spent;

    public function __construct()
    {
        $this->spent = new TokenSpend();
    }

    /**
     * @param list<array<string, mixed>> $record
     */
    public function complete(array $record): void
    {
        $this->status = ConversationMessageStatus::Complete;
        $this->errorCode = null;
        $this->record = $record;
    }

    /**
     * @param list<array<string, mixed>> $record
     * @param list<string>               $clientToolNames
     */
    public function awaitClient(array $record, array $clientToolNames): void
    {
        $this->status = ConversationMessageStatus::AwaitingClient;
        $this->errorCode = null;
        $this->record = $record;
        $this->clientToolNames = $clientToolNames;
    }

    public function interrupt(): void
    {
        $this->status = ConversationMessageStatus::Interrupted;
        $this->errorCode = null;
    }

    public function fail(string $errorCode): void
    {
        $this->status = ConversationMessageStatus::Failed;
        $this->errorCode = $errorCode;
    }

    public function status(): ConversationMessageStatus
    {
        return $this->status;
    }

    public function errorCode(): ?string
    {
        return $this->errorCode;
    }

    /** @return list<array<string, mixed>> */
    public function record(): array
    {
        return $this->record;
    }

    /** @return list<string> */
    public function clientToolNames(): array
    {
        return $this->clientToolNames;
    }

    public function settle(ConversationMessage $stored, TokenSpend $spent): void
    {
        $this->status = $stored->getStatus() ?? $this->status;
        $this->errorCode = ConversationMessageStatus::Failed === $this->status ? ($stored->getErrorCode() ?? $this->errorCode) : null;
        $this->spent = $spent;
    }

    public function spent(): TokenSpend
    {
        return $this->spent;
    }

    /** @return array{status: string, errorCode?: string} */
    public function ending(): array
    {
        return null === $this->errorCode ? ['status' => $this->status->value] : ['status' => $this->status->value, 'errorCode' => $this->errorCode];
    }
}
