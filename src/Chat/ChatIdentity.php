<?php

namespace Mibtech\FoundryBundle\Chat;

use Mibtech\FoundryBundle\Chat\Extension\ChatIdentityInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\UserInterface;

final readonly class ChatIdentity implements ChatIdentityInterface
{
    private const string FIREWALL = 'chat';

    private const string ATTRIBUTE = 'mibtech_foundry.chat';

    public function __construct(
        private TokenStorageInterface $tokenStorage,
    ) {
    }

    public function actAsChat(UserInterface $user): void
    {
        $token = new UsernamePasswordToken($user, self::FIREWALL, $user->getRoles());
        $token->setAttribute(self::ATTRIBUTE, true);
        $this->tokenStorage->setToken($token);
    }

    public function isChat(TokenInterface $token): bool
    {
        return $token->hasAttribute(self::ATTRIBUTE) && true === $token->getAttribute(self::ATTRIBUTE);
    }
}
