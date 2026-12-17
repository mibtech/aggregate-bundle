<?php

namespace Mibtech\FoundryBundle\Chat\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Mibtech\FoundryBundle\Chat\AnswerTail;
use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @implements ProviderInterface<Response>
 */
final readonly class ConversationStreamProvider implements ProviderInterface
{
    /**
     * @param ProviderInterface<object> $items
     */
    public function __construct(
        private ProviderInterface $items,
        private AnswerTail $tail,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?Response
    {
        $conversation = $this->items->provide($operation, $uriVariables, $context);
        if (!$conversation instanceof Conversation) {
            return null;
        }

        $answer = $conversation->getActiveAnswer();
        if (null === $answer || null !== $answer->getStatus()) {
            return new Response(status: Response::HTTP_NO_CONTENT);
        }

        $request = $context['request'] ?? null;
        $lastEventId = $request instanceof Request ? (string) $request->headers->get('Last-Event-ID') : '';

        return $this->tail->response((int) $answer->getId(), ctype_digit($lastEventId) ? (int) $lastEventId : 0);
    }
}
