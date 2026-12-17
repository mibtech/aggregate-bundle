<?php

namespace Mibtech\FoundryBundle\Chat\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Doctrine\ORM\EntityManagerInterface;
use Mibtech\FoundryBundle\Chat\Dto\ConversationRenameInput;
use Mibtech\FoundryBundle\Chat\Entity\Conversation;

/**
 * @implements ProcessorInterface<ConversationRenameInput, Conversation>
 */
final readonly class ConversationRenameProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $em,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Conversation
    {
        $conversation = ReadData::of($context, Conversation::class);
        $conversation->rename(trim((string) $data->title));
        $this->em->flush();

        return $conversation;
    }
}
