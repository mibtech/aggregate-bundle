<?php

namespace Mibtech\FoundryBundle\Chat\Doctrine;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Extension\QueryItemExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use Doctrine\ORM\QueryBuilder;
use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Entity\ConversationFile;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\User\UserInterface;

final readonly class ConversationOwnerExtension implements QueryCollectionExtensionInterface, QueryItemExtensionInterface
{
    public function __construct(private TokenStorageInterface $tokenStorage)
    {
    }

    public function applyToCollection(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $this->restrict($queryBuilder, $queryNameGenerator, $resourceClass);
    }

    public function applyToItem(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, array $identifiers, ?Operation $operation = null, array $context = []): void
    {
        $this->restrict($queryBuilder, $queryNameGenerator, $resourceClass);
    }

    private function restrict(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass): void
    {
        if (!\in_array($resourceClass, [Conversation::class, ConversationMessage::class, ConversationFile::class], true)) {
            return;
        }

        $user = $this->tokenStorage->getToken()?->getUser();
        if (!$user instanceof UserInterface) {
            $queryBuilder->andWhere('1 = 0');

            return;
        }

        $root = $queryBuilder->getRootAliases()[0];
        $conversation = $root;
        if (Conversation::class !== $resourceClass) {
            $conversation = $queryNameGenerator->generateJoinAlias('conversation');
            $queryBuilder->innerJoin(\sprintf('%s.conversation', $root), $conversation);
        }

        $owner = $queryNameGenerator->generateParameterName('conversation_owner');
        $queryBuilder
            ->andWhere(\sprintf('%s.user = :%s', $conversation, $owner))
            ->andWhere(\sprintf('%s.deletedAt IS NULL', $conversation))
            ->setParameter($owner, $user);
    }
}
