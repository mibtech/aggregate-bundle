<?php

namespace Mibtech\FoundryBundle\Tests\Fixtures\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\Ticket;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Writes a ticket as the signed-in person and notifies, a side effect outside the database.
 *
 * @implements ProcessorInterface<Ticket, Ticket>
 */
final readonly class TicketProcessor implements ProcessorInterface
{
    public const string CLOSE = 'ticket_close';

    /** @param ProcessorInterface<Ticket, Ticket> $persist */
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')]
        private ProcessorInterface $persist,
        private TicketMailbox $mailbox,
        private Security $security,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Ticket
    {
        if (self::CLOSE === $operation->getName()) {
            $data->closed = true;
        }
        $data->openedBy ??= $this->security->getUser()?->getUserIdentifier();
        $ticket = $this->persist->process($data, $operation, $uriVariables, $context);
        $this->mailbox->sent[] = $data->title;

        return $ticket;
    }
}
