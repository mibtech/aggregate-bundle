<?php

namespace Mibtech\FoundryBundle\Chat\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Doctrine\ORM\EntityManagerInterface;
use Mibtech\FoundryBundle\Chat\AnswerLauncher;
use Mibtech\FoundryBundle\Chat\AnswerToWrite;
use Mibtech\FoundryBundle\Chat\ContextBuilder;
use Mibtech\FoundryBundle\Chat\ConversationLock;
use Mibtech\FoundryBundle\Chat\Dto\RegenerateInput;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Mibtech\FoundryBundle\Chat\Enum\ConversationMessageRole;
use Mibtech\FoundryBundle\Chat\NotRegenerable;
use Mibtech\FoundryBundle\Chat\Repository\ConversationRepository;
use Mibtech\FoundryBundle\Chat\ShownThread;
use Mibtech\FoundryBundle\Chat\Write\ChatProposals;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @implements ProcessorInterface<RegenerateInput, Response>
 */
final readonly class RegenerateProcessor implements ProcessorInterface
{
    public function __construct(
        private AnswerLauncher $launcher,
        private ContextBuilder $contextBuilder,
        private ChatProposals $proposals,
        private ConversationLock $lock,
        private ShownThread $thread,
        private ConversationRepository $conversations,
        private EntityManagerInterface $em,
        private ClockInterface $clock,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Response
    {
        $question = ReadData::of($context, ConversationMessage::class);
        $request = $context['request'] ?? null;

        return $this->launcher->launch($request instanceof Request ? $request : null, fn (): AnswerToWrite => $this->regenerate($question, $data));
    }

    private function regenerate(ConversationMessage $question, RegenerateInput $data): AnswerToWrite
    {
        if (ConversationMessageRole::User !== $question->getRole()) {
            throw new NotRegenerable();
        }
        $conversation = $question->getConversation();
        $this->conversations->lockForAnswer($conversation);

        $text = null === $data->text ? null : trim($data->text);
        $messageContext = null === $text ? $question->getSentContext() : ($data->context?->toArray() ?? $question->getSentContext());
        $locale = $messageContext['locale'];
        $shown = $conversation->getThread();
        $this->thread->show($conversation, null === $text ? $question : $question->getParent(), $locale);

        $now = $this->clock->now();
        $asked = $question;
        if (null === $text) {
            $versions = $conversation->childrenOf($question);
            $replaced = self::shownChildOf($question, $shown) ?? (end($versions) ?: null);
            $answer = ConversationMessage::answerTo($conversation, $now);
            if (null !== $replaced) {
                $answer->replacing($replaced);
            }
        } else {
            $asked = ConversationMessage::fromPerson($conversation, $text, null, $messageContext, $now, $question->getFileParts());
            $asked->replacing($question);
            $asked->sentToModelAs($this->contextBuilder->modelText($text, $messageContext, $this->proposals->outcomesOf($conversation)));
            $this->em->persist($asked);
            $answer = ConversationMessage::answerTo($conversation, $now);
        }
        $this->lock->claim($conversation, $answer);
        $this->em->persist($answer);

        return new AnswerToWrite($asked, $answer, $locale, $data->clientTools, replaces: $answer->getReplacedVersion());
    }

    /**
     * @param list<ConversationMessage> $thread
     */
    private static function shownChildOf(ConversationMessage $question, array $thread): ?ConversationMessage
    {
        foreach ($thread as $message) {
            if ($message->getParent() === $question) {
                return $message;
            }
        }

        return null;
    }
}
