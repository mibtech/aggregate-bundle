<?php

namespace Mibtech\FoundryBundle\Chat\Write;

use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Mibtech\FoundryBundle\Chat\Enum\ConversationMessagePartType;
use Psr\Clock\ClockInterface;

/**
 * A proposal as the chat's page shows it: a `data-proposal` part, the card the person applies. Its
 * status is read live from the proposal, so a stored part keeps only what was proposed.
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
    ) {
    }

    /**
     * @param array{before: array<string, mixed>|null, after: array<string, mixed>|null, effect?: string|null} $preview
     *
     * @return array{type: string, id: string, data: array<string, mixed>}
     */
    public static function card(WriteProposal $proposal, WriteOperation $write, array $preview): array
    {
        return ['type' => ConversationMessagePartType::Proposal->value, 'id' => $proposal->reference, 'data' => [
            'proposal' => $proposal->reference,
            'operation' => $proposal->operation,
            'kind' => $write->kind,
            'target' => $proposal->target,
            'preview' => $preview,
            'expiresAt' => $proposal->expiresAt->format(\DATE_ATOM),
            'status' => self::PENDING,
            'outcome' => null,
        ]];
    }

    /**
     * @param array<string, mixed> $part
     *
     * @return array<string, mixed>
     */
    public static function stored(array $part): array
    {
        $part['data'] = array_diff_key((array) $part['data'], ['status' => null, 'outcome' => null]);

        return $part;
    }

    /** @param array<string, mixed> $part */
    public static function isCard(array $part): bool
    {
        return ConversationMessagePartType::Proposal->value === ($part['type'] ?? null);
    }

    /**
     * @param list<array<string, mixed>> $parts
     *
     * @return list<array<string, mixed>>
     */
    public function withStatus(array $parts): array
    {
        return array_map(fn (array $part): array => self::isCard($part) ? $this->live($part) : $part, $parts);
    }

    /**
     * @param array<string, mixed> $part
     *
     * @return array<string, mixed>
     */
    public function live(array $part): array
    {
        [$status, $outcome] = $this->statusOf($this->store->find((string) $part['id']));
        $part['data'] = [...(array) $part['data'], 'status' => $status, 'outcome' => $outcome];

        return $part;
    }

    /** @param list<ConversationMessage> $messages */
    public function expireOn(array $messages): void
    {
        $references = [];
        foreach ($messages as $message) {
            foreach (array_filter($message->getPartsAsSent(), self::isCard(...)) as $part) {
                $references[] = (string) $part['id'];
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
            foreach (array_filter($message->getPartsAsSent(), self::isCard(...)) as $part) {
                $data = $this->live($part)['data'];
                if ($shown ? self::EXPIRED !== $data['status'] : \in_array($data['status'], [self::APPLIED, self::APPLYING], true)) {
                    $lines[] = \sprintf('Proposal %s (%s %s): %s.', $data['proposal'], $data['operation'], $data['target'] ?? 'new record', match ($data['status']) {
                        self::APPLIED => 'applied by the person',
                        self::APPLYING => 'being applied',
                        self::FAILED => 'not applied, refused at apply ('.($data['outcome']['reason'] ?? 'refused').')',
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
