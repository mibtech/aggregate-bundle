<?php

namespace Mibtech\FoundryBundle\Chat\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Doctrine\ORM\EntityManagerInterface;
use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Psr\Clock\ClockInterface;

/**
 * @implements ProcessorInterface<Conversation, null>
 */
final readonly class ConversationDeleteProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private ClockInterface $clock,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): null
    {
        ReadData::of($context, Conversation::class)->delete($this->clock->now());
        $this->em->flush();

        return null;
    }
}
