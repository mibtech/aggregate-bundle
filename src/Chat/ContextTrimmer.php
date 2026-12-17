<?php

namespace Mibtech\FoundryBundle\Chat;

use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Mibtech\FoundryBundle\Chat\Enum\ConversationMessageRole;
use Psr\Log\LoggerInterface;

final readonly class ContextTrimmer
{
    /** Room for the model's thinking as well as the summary, still capped by the budget left. */
    private const int SUMMARY_MAX_TOKENS = 8192;

    public function __construct(
        private Claude $claude,
        private TurnRecord $turnRecord,
        private ChatSettings $settings,
        private LoggerInterface $logger,
    ) {
    }

    public function trim(Conversation $conversation): void
    {
        $context = self::contextOf($conversation);
        $trimmable = $this->trimmable($conversation);
        if ($context <= $this->settings->contextThreshold || [] === $trimmable) {
            return;
        }

        $tokensPerChar = $context / max(1, $this->sentChars($conversation));
        $floor = $context - (int) ($this->charsOf($conversation, $trimmable) * $tokensPerChar);
        if ($floor > $this->settings->contextThreshold) {
            $this->logger->info('Chat conversation {conversation} not trimmed: what a trimming keeps (instructions, tools, the latest {turns} turns) is about {floor} tokens, above the threshold of {threshold}.', ['conversation' => $conversation->getId(), 'turns' => $this->settings->verbatimTurns, 'floor' => $floor, 'threshold' => $this->settings->contextThreshold]);

            return;
        }

        $clearUpTo = $this->clearingBoundary($conversation, $trimmable, $context, $tokensPerChar);
        if (null !== $clearUpTo) {
            $conversation->clearToolResultsUpTo($clearUpTo);

            return;
        }

        $through = (int) end($trimmable)->getId();
        try {
            $conversation->summarize($this->summaryOf($conversation, $trimmable), $through);
        } catch (\Throwable $failure) {
            // Without a summary the next request still drops the trimmed results, which hold most of the context.
            $conversation->clearToolResultsUpTo($through);

            throw $failure;
        }
    }

    /**
     * @param non-empty-list<ConversationMessage> $trimmable
     */
    private function clearingBoundary(Conversation $conversation, array $trimmable, int $context, float $tokensPerChar): ?int
    {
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

        $summary = $this->claude->complete($this->settings->model, $this->settings->summaryInstruction, implode("\n\n", $transcript), self::SUMMARY_MAX_TOKENS);
        if ('' === trim($summary)) {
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
        $covered = array_filter($conversation->getThread(), static fn (ConversationMessage $message): bool => !$conversation->summaryCovers($message));

        return \strlen((string) $conversation->getSummary()) + $this->charsOf($conversation, $covered);
    }

    /** @param array<ConversationMessage> $messages */
    private function charsOf(Conversation $conversation, array $messages): int
    {
        $chars = 0;
        foreach ($messages as $message) {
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
            foreach (\is_array($replayed['content']) ? $replayed['content'] : [] as $block) {
                if (\in_array($block['type'] ?? null, ContextBuilder::CLEARABLE_RESULTS, true)) {
                    $chars += \strlen(\is_string($block['content'] ?? null) ? $block['content'] : (string) json_encode($block['content'] ?? null));
                }
            }
        }

        return $chars;
    }

    private static function contextOf(Conversation $conversation): int
    {
        return $conversation->getActiveLeaf()?->getUsage()->context ?? 0;
    }
}
