<?php

namespace Mibtech\FoundryBundle\Chat;

use ApiPlatform\Metadata\HttpOperation;
use Mibtech\FoundryBundle\Chat\Extension\WritePolicyInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/** The chat may propose whatever the person may do: the person applies each write, as themselves. */
final readonly class UserRightsWritePolicy implements WritePolicyInterface
{
    public function allows(UserInterface $user, HttpOperation $operation): bool
    {
        return true;
    }
}
