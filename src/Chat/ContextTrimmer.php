<?php

namespace Mibtech\FoundryBundle\Chat;

use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Mibtech\FoundryBundle\Chat\Enum\ConversationMessageRole;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\ToolCallMessage;

final readonly class ContextTrimmer
{
    private const int SUMMARY_MAX_TOKENS = 2048;

    public function __construct(
        private ChatAgentFactory $agents,
        private TurnRecord $turnRecord,
        private ChatSettings $settings,
    ) {
    }

    public function trim(Conversation $conversation): void
    {
        $context = self::contextOf($conversation);
        $trimmable = $this->trimmable($conversation);
        if ($context <= $this->settings->contextThreshold || [] === $trimmable) {
            return;
        }

        $clearUpTo = $this->clearingBoundary($conversation, $trimmable, $context);
        if (null !== $clearUpTo) {
            $conversation->clearToolResultsUpTo($clearUpTo);

            return;
        }

        $conversation->summarize($this->summaryOf($conversation, $trimmable), (int) end($trimmable)->getId());
    }

    /**
     * @param non-empty-list<ConversationMessage> $trimmable
     */
    private function clearingBoundary(Conversation $conversation, array $trimmable, int $context): ?int
    {
        $tokensPerChar = $context / max(1, $this->sentChars($conversation));
        $toFree = $context - intdiv($this->settings->contextThreshold, 2);

        $freed = 0.0;
        foreach ($trimmable as $message) {
            if ($conversation->hasClearedResultsOf($message)) {
                continue;
            }
            $freed += $this->resultChars($message) * $tokensPerChar;
            if ($freed >= $toFree) {
                return $message->getId();
            }
        }

        return null;
    }

    /**
     * @param non-empty-list<ConversationMessage> $trimmable
     */
    private function summaryOf(Conversation $conversation, array $trimmable): string
    {
        $transcript = null === $conversation->getSummary() ? [] : [$conversation->getSummary()];
        foreach ($trimmable as $message) {
            if ('' !== $message->getText()) {
                $transcript[] = $message->getRole()->value.': '.$message->getText();
            }
        }

        $summary = $this->agents->auxiliary()->call(new MessageBag(Message::forSystem($this->settings->summaryInstruction), Message::ofUser(implode("\n\n", $transcript))), ['max_tokens' => self::SUMMARY_MAX_TOKENS])->getContent();
        if (!\is_string($summary) || '' === trim($summary)) {
            throw new \UnexpectedValueException('The summary call returned no text.');
        }

        return trim($summary);
    }

    /**
     * @return list<ConversationMessage>
     */
    private function trimmable(Conversation $conversation): array
    {
        $messages = $conversation->getThread();
        $questions = array_keys(array_filter($messages, static fn (ConversationMessage $message): bool => ConversationMessageRole::User === $message->getRole()));
        $firstVerbatim = \array_slice($questions, -$this->settings->verbatimTurns, 1)[0] ?? 0;

        return array_values(array_filter(
            \array_slice($messages, 0, $firstVerbatim),
            static fn (ConversationMessage $message): bool => !$conversation->summaryCovers($message),
        ));
    }

    private function sentChars(Conversation $conversation): int
    {
        $chars = \strlen((string) $conversation->getSummary());
        foreach ($conversation->getThread() as $message) {
            if ($conversation->summaryCovers($message)) {
                continue;
            }
            $chars += match (true) {
                ConversationMessageRole::User === $message->getRole() => \strlen($message->getModelText() ?? $message->getText()),
                $conversation->hasClearedResultsOf($message) => \strlen($message->getText()),
                default => \strlen($message->getText()) + $this->resultChars($message),
            };
        }

        return $chars;
    }

    private function resultChars(ConversationMessage $message): int
    {
        $chars = 0;
        foreach ($this->turnRecord->messages($message->getTurnRecord() ?? []) as $replayed) {
            if ($replayed instanceof ToolCallMessage) {
                $chars += \strlen((string) $replayed->asText());
            }
        }

        return $chars;
    }

    private static function contextOf(Conversation $conversation): int
    {
        return $conversation->getActiveLeaf()?->getUsage()->context ?? 0;
    }
}
