<?php

namespace Mibtech\FoundryBundle\Chat\Extension;

use ApiPlatform\Metadata\HttpOperation;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Whether the chat may propose a write for the person. The route's own security still runs when
 * the person applies it. Replace the service to change it.
 */
interface WritePolicyInterface
{
    public function allows(UserInterface $user, HttpOperation $operation): bool;
}
