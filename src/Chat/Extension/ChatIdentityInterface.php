<?php

namespace Mibtech\FoundryBundle\Chat\Extension;

use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * How a chat turn runs as the person: with their rights, and marked as the chat, so the
 * sensitive-field layer treats what the chat reads. Replace the service to change it.
 */
interface ChatIdentityInterface
{
    public function actAsChat(UserInterface $user): void;

    public function isChat(TokenInterface $token): bool;
}
