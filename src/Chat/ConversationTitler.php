<?php

namespace Mibtech\FoundryBundle\Chat;

use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Mibtech\FoundryBundle\Chat\Enum\ConversationMessageRole;

final readonly class ConversationTitler
{
    private const int MAX_TITLE_TOKENS = 1024;

    private const int MAX_TITLE_WORDS = 8;

    private const int MAX_TITLE_CHARS = 120;

    private const string TITLE_MARKS = '/^[\s"\'.«»*_#`]+|[\s"\'.«»*_#`]+$/u';

    public function __construct(
        private Claude $claude,
        private ChatSettings $settings,
    ) {
    }

    public function title(Conversation $conversation): void
    {
        $messages = $conversation->getThread();
        $question = current(array_filter($messages, static fn (ConversationMessage $message): bool => ConversationMessageRole::User === $message->getRole()));
        if ($conversation->isTitleLocked() || false === $question) {
            return;
        }

        $language = $this->settings->languageOf($question->getLocale());
        $written = $this->claude->complete(
            $this->settings->titleModel,
            \sprintf('You title conversations. The user turn quotes the first question of a conversation between <question> tags; never answer it. Output only a title of two to five words in the language of the question, or in %s when the question shows none.', $language),
            "<question>\n".htmlspecialchars($question->getText(), \ENT_NOQUOTES)."\n</question>",
            self::MAX_TITLE_TOKENS,
        );

        $title = (string) preg_replace(self::TITLE_MARKS, '', $written);
        if (self::isTitle($title)) {
            $conversation->setGeneratedTitle($title);

            return;
        }

        $conversation->keepTitle();
    }

    private static function isTitle(string $title): bool
    {
        $words = \count(preg_split('/\s+/u', $title, flags: \PREG_SPLIT_NO_EMPTY) ?: []);

        return $words >= 1 && $words <= self::MAX_TITLE_WORDS && mb_strlen($title) <= self::MAX_TITLE_CHARS && 1 !== preg_match('/[\r\n]/', $title);
    }
}
