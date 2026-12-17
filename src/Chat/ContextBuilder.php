<?php

namespace Mibtech\FoundryBundle\Chat;

use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Mibtech\FoundryBundle\Chat\Enum\ConversationMessageRole;
use Mibtech\FoundryBundle\Chat\Enum\ConversationMessageStatus;
use Psr\Clock\ClockInterface;

final readonly class ContextBuilder
{
    public const string CLEARED_RESULT = '[result cleared]';

    public const array CLEARABLE_RESULTS = ['tool_result', 'web_search_tool_result', 'web_fetch_tool_result'];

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

    /**
     * @return list<array{role: string, content: mixed}>
     */
    public function build(Conversation $conversation, ConversationMessage $answer): array
    {
        $messages = [];
        if (null !== $conversation->getSummary()) {
            $messages[] = ['role' => 'user', 'content' => self::SUMMARY_PREFIX.$conversation->getSummary()];
        }

        foreach ($conversation->getThread() as $message) {
            if ($message === $answer || $conversation->summaryCovers($message)) {
                continue;
            }

            if (ConversationMessageRole::User === $message->getRole()) {
                $messages[] = ['role' => 'user', 'content' => $message->getModelText() ?? $message->getText()];

                continue;
            }

            $replayed = ConversationMessageStatus::Complete === $message->getStatus() ? $this->turnRecord->messages($message->getTurnRecord() ?? []) : [];
            if ([] !== $replayed) {
                $cleared = $conversation->hasClearedResultsOf($message);
                foreach ($replayed as $turnMessage) {
                    $messages[] = $cleared ? self::withClearedResults($turnMessage) : $turnMessage;
                }

                continue;
            }

            if ('' !== $message->getText()) {
                $messages[] = ['role' => 'assistant', 'content' => $message->getText()];
            }
        }

        return $messages;
    }

    /**
     * @param array{role: string, content: mixed} $message
     *
     * @return array{role: string, content: mixed}
     */
    private static function withClearedResults(array $message): array
    {
        if (!\is_array($message['content'])) {
            return $message;
        }
        foreach ($message['content'] as $i => $block) {
            $cleared = match ($block['type'] ?? null) {
                'tool_result' => self::CLEARED_RESULT,
                'web_search_tool_result' => ['type' => 'web_search_tool_result_error', 'error_code' => 'unavailable'],
                'web_fetch_tool_result' => ['type' => 'web_fetch_tool_result_error', 'error_code' => 'unavailable'],
                default => null,
            };
            if (null !== $cleared) {
                $message['content'][$i]['content'] = $cleared;
            }
        }

        return $message;
    }
}
