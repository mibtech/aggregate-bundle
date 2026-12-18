<?php

namespace Mibtech\FoundryBundle\Chat;

use ApiPlatform\Metadata\IriConverterInterface;
use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Entity\ConversationFile;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Mibtech\FoundryBundle\Chat\Enum\ConversationMessagePartType;
use Mibtech\FoundryBundle\Chat\Enum\ConversationMessageRole;
use Mibtech\FoundryBundle\Chat\Enum\ConversationMessageStatus;
use Mibtech\FoundryBundle\Sensitivity\SensitiveFieldResolver;
use Mibtech\FoundryBundle\Sensitivity\SensitivityApplier;
use Mibtech\FoundryBundle\Sensitivity\Treatment;
use Psr\Clock\ClockInterface;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;

final readonly class ContextBuilder
{
    public const string CLEARED_RESULT = '[result cleared]';

    public const array CLEARABLE_RESULTS = ['tool_result', 'web_search_tool_result', 'web_fetch_tool_result'];

    /** The user's property that names them, as Foundry's skeleton has it. */
    public const string PERSON_NAME = 'displayName';

    private const string SUMMARY_PREFIX = 'Earlier in this conversation: ';

    public function __construct(
        private TurnRecord $turnRecord,
        private ChatSettings $settings,
        private ClockInterface $clock,
        private IriConverterInterface $iris,
        private PropertyAccessorInterface $properties,
        private SensitiveFieldResolver $sensitiveFields,
        private SensitivityApplier $sensitivity,
    ) {
    }

    /**
     * The configured prompt, then the person asking: their record and their name as the chat's tools serve it.
     * The person comes last so that what every conversation shares stays the start of the prompt.
     */
    public function system(Conversation $conversation): string
    {
        $person = $conversation->getUser();
        $asker = 'The person asking is the record '.$this->iris->getIriFromResource($person);
        $name = $this->nameOf($person);
        if (null !== $name) {
            $asker .= ', named '.json_encode($name, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        }

        return $this->settings->systemPrompt."\n\n".$asker.'. "I", "me", "my" and "mine" in their messages mean this record.';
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
     * @param list<FileRef> $files the conversation's files
     *
     * @return list<array{role: string, content: mixed}>
     */
    public function build(Conversation $conversation, ConversationMessage $answer, array $files = []): array
    {
        $byUrl = [];
        foreach ($files as $file) {
            $byUrl[(string) $this->iris->getIriFromResource(ConversationFile::class, context: ['uri_variables' => ['id' => $file->id]])] = $file;
        }
        $messages = [];
        if (null !== $conversation->getSummary()) {
            $messages[] = ['role' => 'user', 'content' => self::SUMMARY_PREFIX.$conversation->getSummary()];
        }

        foreach ($conversation->getThread() as $message) {
            if ($message === $answer || $conversation->summaryCovers($message)) {
                continue;
            }

            if (ConversationMessageRole::User === $message->getRole()) {
                $messages[] = ['role' => 'user', 'content' => $this->questionContent($message, $byUrl)];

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
     * @param array<string, FileRef> $files the conversation's files, by their URL
     *
     * @return string|list<array<string, mixed>>
     */
    private function questionContent(ConversationMessage $question, array $files): string|array
    {
        $text = $question->getModelText() ?? $question->getText();
        $blocks = [];
        foreach ($question->getParts() as $part) {
            $file = ConversationMessagePartType::File->value === $part['type'] ? ($files[$part['url']] ?? null) : null;
            $block = null === $file ? null : ChatFiles::block($file, $this->settings->codeExecution);
            if (null !== $block) {
                $blocks[] = $block;
            }
        }

        return [] === $blocks ? $text : [...$blocks, ['type' => 'text', 'text' => $text]];
    }

    private function nameOf(object $person): ?string
    {
        $treatment = $this->sensitiveFields->forClass($person::class)[self::PERSON_NAME] ?? null;
        if (Treatment::Hidden === $treatment || !$this->properties->isReadable($person, self::PERSON_NAME)) {
            return null;
        }
        $name = $this->properties->getValue($person, self::PERSON_NAME);
        if (!\is_string($name) || '' === trim($name)) {
            return null;
        }

        return null === $treatment ? $name : (string) $this->sensitivity->apply($name, $treatment);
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
