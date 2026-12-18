<?php

namespace Mibtech\FoundryBundle\Chat\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use Mibtech\FoundryBundle\Chat\Entity\ConversationFile;

/**
 * Written through DBAL and DQL updates: a worker writes them while a tool's sub-request may clear
 * the entity manager, so they never wait for a flush.
 *
 * @extends ServiceEntityRepository<ConversationFile>
 */
class ConversationFileRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ConversationFile::class);
    }

    public function insert(ConversationFile $file): void
    {
        $metadata = $this->getClassMetadata();
        $values = [
            'id' => [$file->getId(), Types::STRING],
            'filename' => [$file->getFilename(), Types::STRING],
            'mediaType' => [$file->getMediaType(), Types::STRING],
            'size' => [$file->getSize(), Types::INTEGER],
            'content' => [$file->getContent(), Types::BLOB],
            'anthropicFileId' => [$file->getAnthropicFileId(), Types::STRING],
            'createdAt' => [$file->getCreatedAt(), Types::DATETIMETZ_IMMUTABLE],
        ];
        $row = [$metadata->getSingleAssociationJoinColumnName('conversation') => $file->getConversation()->getId()];
        $types = [Types::INTEGER];
        foreach ($values as $field => [$value, $type]) {
            $row[$metadata->getColumnName($field)] = $value;
            $types[] = $type;
        }

        $this->getEntityManager()->getConnection()->insert($metadata->getTableName(), $row, $types);
    }

    public function rememberUpload(ConversationFile $file, string $anthropicFileId): void
    {
        $file->sentToAnthropicAs($anthropicFileId);
        $this->createQueryBuilder('file')
            ->update()
            ->set('file.anthropicFileId', ':anthropicFileId')
            ->where('file.id = :id')
            ->setParameter('anthropicFileId', $anthropicFileId)
            ->setParameter('id', $file->getId())
            ->getQuery()
            ->execute();
    }

    /** @return list<string> */
    public function anthropicFileIdsOfPurgeable(\DateTimeImmutable $deletedBefore, \DateTimeImmutable $untouchedBefore): array
    {
        return array_values(array_map(strval(...), $this->createQueryBuilder('file')
            ->select('file.anthropicFileId')
            ->innerJoin('file.conversation', 'conversation')
            ->where('file.anthropicFileId IS NOT NULL')
            ->andWhere('conversation.deletedAt < :deletedBefore OR conversation.updatedAt < :untouchedBefore')
            ->setParameter('deletedBefore', $deletedBefore)
            ->setParameter('untouchedBefore', $untouchedBefore)
            ->getQuery()
            ->getSingleColumnResult()));
    }
}
