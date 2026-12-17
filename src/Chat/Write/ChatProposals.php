<?php

namespace Mibtech\FoundryBundle\Chat\Write;

use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Mibtech\FoundryBundle\Chat\Enum\ConversationMessagePartType;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A proposal as the chat's page shows it: the `propose` call awaiting the person's approval. What
 * became of it is read live from the proposal, so a stored part keeps only what was proposed.
 */
final readonly class ChatProposals
{
    public const string PENDING = 'pending';
    public const string APPLYING = 'applying';
    public const string APPLIED = 'applied';
    public const string FAILED = 'failed';
    public const string EXPIRED = 'expired';

    public function __construct(
        private WriteProposalStore $store,
        private ClockInterface $clock,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @param array{before: array<string, mixed>|null, after: array<string, mixed>|null, effect?: string|null} $preview
     *
     * @return array{id: string, descriptor: array<string, mixed>}
     */
    public static function approval(WriteProposal $proposal, WriteOperation $write, array $preview): array
    {
        return ['id' => $proposal->reference, 'descriptor' => [
            'operation' => $proposal->operation,
            'kind' => $write->kind,
            'target' => $proposal->target,
            'preview' => $preview,
            'expiresAt' => $proposal->expiresAt->format(\DATE_ATOM),
        ]];
    }

    /** @param array<string, mixed> $part */
    public static function isProposal(array $part): bool
    {
        return ConversationMessagePartType::DynamicTool->value === $part['type'] && isset($part['approval']['id']);
    }

    /**
     * @param list<array<string, mixed>> $parts
     *
     * @return list<array<string, mixed>>
     */
    public function withStatus(array $parts): array
    {
        return array_map(fn (array $part): array => self::isProposal($part) ? $this->live($part) : $part, $parts);
    }

    /**
     * @param array<string, mixed> $part
     *
     * @return array<string, mixed>
     */
    public function live(array $part, ?string $locale = null): array
    {
        [$status, $outcome] = $this->statusOf($this->store->find((string) $part['approval']['id']));
        $approval = (array) $part['approval'];
        $reason = fn (string $code): string => $this->translator->trans('proposal.'.$code, [], 'chat', $locale);

        return match ($status) {
            self::PENDING => $part,
            self::APPLYING => array_replace($part, ['state' => ConversationMessage::TOOL_APPROVAL_RESPONDED, 'approval' => $approval + ['approved' => true]]),
            self::APPLIED => array_replace($part, ['state' => ConversationMessage::TOOL_DONE, 'output' => $outcome, 'approval' => $approval + ['approved' => true]]),
            self::FAILED => array_replace($part, ['state' => ConversationMessage::TOOL_FAILED, 'errorText' => $reason((string) ($outcome['reason'] ?? 'failed')), 'approval' => $approval + ['approved' => true]]),
            default => array_replace($part, ['state' => ConversationMessage::TOOL_DENIED, 'approval' => $approval + ['approved' => false, 'reason' => $reason(self::EXPIRED)]]),
        };
    }

    /** @param list<ConversationMessage> $messages */
    public function expireOn(array $messages): void
    {
        $references = [];
        foreach ($messages as $message) {
            foreach (array_filter($message->getPartsAsSent(), self::isProposal(...)) as $part) {
                $references[] = (string) $part['approval']['id'];
            }
        }
        $this->store->expire($references);
    }

    /**
     * What became of the conversation's proposals, for the model: a person applies a card after the
     * answer that proposed it has ended, so only the next question can tell the model.
     *
     * @return list<string>
     */
    public function outcomesOf(Conversation $conversation): array
    {
        $lines = [];
        $thread = $conversation->getThread();
        foreach ($conversation->getMessages() as $message) {
            $shown = \in_array($message, $thread, true);
            foreach (array_filter($message->getPartsAsSent(), self::isProposal(...)) as $part) {
                $reference = (string) $part['approval']['id'];
                $proposed = (array) $part['approval']['descriptor'];
                [$status, $outcome] = $this->statusOf($this->store->find($reference));
                if ($shown ? self::EXPIRED !== $status : \in_array($status, [self::APPLIED, self::APPLYING], true)) {
                    $lines[] = \sprintf('Proposal %s (%s %s): %s.', $reference, $proposed['operation'], $proposed['target'] ?? 'new record', match ($status) {
                        self::APPLIED => 'applied by the person',
                        self::APPLYING => 'being applied',
                        self::FAILED => 'not applied, refused at apply ('.($outcome['reason'] ?? 'refused').')',
                        default => 'awaiting the person',
                    });
                }
            }
        }

        return $lines;
    }

    /** @return array{string, array<string, mixed>|null} */
    private function statusOf(?WriteProposal $proposal): array
    {
        return match (true) {
            null === $proposal => [self::EXPIRED, null],
            WriteProposalStatus::Applied === $proposal->status => [self::APPLIED, ['applied' => $proposal->outcome['applied'] ?? null]],
            WriteProposalStatus::Failed === $proposal->status => [self::FAILED, ['reason' => $proposal->outcome['reason'] ?? null]],
            WriteProposalStatus::Applying === $proposal->status => [self::APPLYING, null],
            $proposal->isExpiredAt($this->clock->now()) => [self::EXPIRED, null],
            default => [self::PENDING, null],
        };
    }
}
