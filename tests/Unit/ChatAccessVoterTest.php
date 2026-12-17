<?php

namespace Mibtech\FoundryBundle\Tests\Unit;

use Mibtech\FoundryBundle\Chat\ChatAccess;
use Mibtech\FoundryBundle\Chat\ChatIdentity;
use Mibtech\FoundryBundle\Chat\Security\ChatAccessVoter;
use Mibtech\FoundryBundle\Sensitivity\DirectCaller;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class ChatAccessVoterTest extends TestCase
{
    public function testThePersonUsesTheChatWhenTheProjectsExpressionAdmitsThem(): void
    {
        [$voter, $token] = self::voter(admitted: true);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($token, null, [ChatAccess::ATTRIBUTE], new Vote()));
    }

    public function testThePersonTheExpressionRefusesIsDenied(): void
    {
        [$voter, $token] = self::voter(admitted: false);

        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($token, null, [ChatAccess::ATTRIBUTE], new Vote()));
    }

    public function testTheChatItselfIsDeniedWhateverTheExpression(): void
    {
        [$voter, $token, $identity] = self::voter(admitted: true);
        $identity->actAsChat(new InMemoryUser('person', null, ['ROLE_USER']));

        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($token, null, [ChatAccess::ATTRIBUTE], new Vote()));
    }

    /** @return array{ChatAccessVoter, UsernamePasswordToken, ChatIdentity} */
    private static function voter(bool $admitted): array
    {
        $tokens = new TokenStorage();
        $token = new UsernamePasswordToken(new InMemoryUser('person', null, ['ROLE_USER']), 'main', ['ROLE_USER']);
        $tokens->setToken($token);
        $identity = new ChatIdentity($tokens);
        $checker = new class($admitted) implements AuthorizationCheckerInterface {
            public function __construct(private readonly bool $admitted)
            {
            }

            public function isGranted(mixed $attribute, mixed $subject = null, ?\Symfony\Component\Security\Core\Authorization\AccessDecision $accessDecision = null): bool
            {
                return $attribute instanceof Expression && "is_granted('chat:use')" === (string) $attribute && $this->admitted;
            }
        };

        return [new ChatAccessVoter($checker, new DirectCaller($tokens, $identity), "is_granted('chat:use')"), $token, $identity];
    }
}
