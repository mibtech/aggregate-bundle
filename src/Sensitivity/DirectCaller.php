<?php

namespace Mibtech\FoundryBundle\Sensitivity;

use Mibtech\FoundryBundle\Chat\Extension\ChatIdentityInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/** A person signed in to the API reads the real values; the chat, or a caller with no user, does not. */
final readonly class DirectCaller
{
    public function __construct(
        private TokenStorageInterface $tokenStorage,
        private ChatIdentityInterface $chatIdentity,
    ) {
    }

    public function isDirect(): bool
    {
        $token = $this->tokenStorage->getToken();

        return null !== $token?->getUser() && !$this->chatIdentity->isChat($token);
    }
}
