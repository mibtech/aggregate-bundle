<?php

namespace Mibtech\FoundryBundle\Tests\Fixtures\Worker;

use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Extension\ChatIdentityInterface;
use Mibtech\FoundryBundle\Chat\Tool\Toolbox;
use Mibtech\FoundryBundle\Chat\Tool\ToolResult;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserProviderInterface;

#[AsMessageHandler]
final class ChatTurnHandler
{
    /** @var list<list<ToolResult>> each turn's results; static, as the worker resets its services between turns */
    public static array $turns = [];

    /** @param UserProviderInterface<\Symfony\Component\Security\Core\User\UserInterface> $users */
    public function __construct(
        private readonly Toolbox $toolbox,
        private readonly ChatIdentityInterface $identity,
        #[Autowire(service: 'security.user.provider.concrete.users')]
        private readonly UserProviderInterface $users,
    ) {
    }

    public function __invoke(ChatTurn $turn): void
    {
        $person = new InMemoryUser('nobody', null);
        if (null !== $turn->user) {
            $person = $this->users->loadUserByIdentifier($turn->user);
            $this->identity->actAsChat($person);
        }

        $conversation = new Conversation($person, new \DateTimeImmutable());
        $results = [];
        foreach ($turn->calls as [$tool, $arguments]) {
            $results[] = $this->toolbox->call($tool, $arguments, $conversation);
        }
        self::$turns[] = $results;
    }
}
