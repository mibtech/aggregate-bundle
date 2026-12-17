<?php

namespace Mibtech\FoundryBundle\Chat;

use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Mibtech\FoundryBundle\Chat\Enum\ConversationMessageRole;
use Mibtech\FoundryBundle\Chat\Enum\ConversationMessageStatus;
use Psr\Clock\ClockInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\ToolCallMessage;

final readonly class ContextBuilder
{
    public const string CLEARED_RESULT = '[result cleared]';

    private const string SUMMARY_PREFIX = 'Earlier in this conversation: ';

    public function __construct(
        private TurnRecord $turnRecord,
        private ChatSettings $settings,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param array{locale: string, timezone: string, query?: ?string} $context
     * @param list<string>                                             $proposalOutcomes
     */
    public function modelText(string $text, array $context, array $proposalOutcomes = []): string
    {
        $today = $this->clock->now()->setTimezone(new \DateTimeZone($context['timezone']))->format('Y-m-d');
        $preamble = \sprintf('Reply in the language the message below is written in; only when it shows none, in %s. Time zone: %s. Today: %s.', $this->settings->languageOf($context['locale']), $context['timezone'], $today);
        if (null !== ($context['query'] ?? null)) {
            $preamble .= "\nPage open while asking, background and not part of the question: ".$context['query'];
        }
        foreach ($proposalOutcomes as $outcome) {
            $preamble .= "\n".$outcome;
        }

        return $preamble."\n\n".$text;
    }

    public function build(Conversation $conversation, ConversationMessage $answer): MessageBag
    {
        $bag = new MessageBag();
        if (null !== $conversation->getSummary()) {
            $bag = $bag->with(Message::ofUser(self::SUMMARY_PREFIX.$conversation->getSummary()));
        }

        foreach ($conversation->getThread() as $message) {
            if ($message === $answer || $conversation->summaryCovers($message)) {
                continue;
            }

            if (ConversationMessageRole::User === $message->getRole()) {
                $bag = $bag->with(Message::ofUser($message->getModelText() ?? $message->getText()));

                continue;
            }

            if (self::isWholeTurn($message)) {
                $cleared = $conversation->hasClearedResultsOf($message);
                foreach ($this->turnRecord->messages($message->getTurnRecord() ?? []) as $replayed) {
                    $bag = $bag->with($cleared && $replayed instanceof ToolCallMessage ? Message::ofToolCall($replayed->getToolCall(), self::CLEARED_RESULT) : $replayed);
                }

                continue;
            }

            if ('' !== $message->getText()) {
                $bag = $bag->with(Message::ofAssistant($message->getText()));
            }
        }

        return $bag;
    }

    private static function isWholeTurn(ConversationMessage $answer): bool
    {
        return ConversationMessageStatus::Complete === $answer->getStatus() && [] !== ($answer->getTurnRecord() ?? []);
    }
}
