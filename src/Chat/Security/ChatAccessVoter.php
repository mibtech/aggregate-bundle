<?php

namespace Mibtech\FoundryBundle\Chat\Security;

use Mibtech\FoundryBundle\Chat\ChatAccess;
use Mibtech\FoundryBundle\Sensitivity\DirectCaller;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Grants the chat's routes to a person whom the project's access expression admits. The chat
 * itself is refused, so its tools never reach a conversation.
 *
 * @extends Voter<string, mixed>
 */
final class ChatAccessVoter extends Voter
{
    public function __construct(
        private readonly AuthorizationCheckerInterface $authorizationChecker,
        private readonly DirectCaller $directCaller,
        private readonly string $accessExpression,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return ChatAccess::ATTRIBUTE === $attribute;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        return $this->directCaller->isDirect() && $this->authorizationChecker->isGranted(new Expression($this->accessExpression));
    }
}
