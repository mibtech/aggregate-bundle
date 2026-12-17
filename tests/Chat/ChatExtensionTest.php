<?php

namespace Mibtech\FoundryBundle\Tests\Chat;

use ApiPlatform\Metadata\Post;
use Mibtech\FoundryBundle\Chat\Extension\ChatIdentityInterface;
use Mibtech\FoundryBundle\Chat\UserRightsWritePolicy;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class ChatExtensionTest extends KernelTestCase
{
    public function testTheChatRunsAsThePersonAndIsMarkedAsTheChat(): void
    {
        $person = new InMemoryUser('person', null, ['ROLE_USER']);
        $identity = self::getContainer()->get(ChatIdentityInterface::class);
        \assert($identity instanceof ChatIdentityInterface);
        $tokens = self::getContainer()->get('security.token_storage');
        \assert($tokens instanceof TokenStorageInterface);

        $identity->actAsChat($person);
        $token = $tokens->getToken();

        self::assertNotNull($token);
        self::assertSame($person, $token->getUser());
        self::assertSame(['ROLE_USER'], $token->getRoleNames());
        self::assertTrue($identity->isChat($token));
        self::assertFalse($identity->isChat(new UsernamePasswordToken($person, 'main', ['ROLE_USER'])), 'the person signed in is not the chat');
    }

    public function testTheDefaultWritePolicyLeavesWritesToThePersonsRights(): void
    {
        self::assertTrue(new UserRightsWritePolicy()->allows(new InMemoryUser('person', null), new Post()));
    }

    public function testTheAccessExpressionDefaultsToTheChatPermission(): void
    {
        self::assertSame("is_granted('chat:use')", self::getContainer()->getParameter('mibtech_foundry.chat.access_expression'));
    }
}
