<?php

namespace Mibtech\FoundryBundle\Chat\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Entity\ConversationFile;
use Mibtech\FoundryBundle\Chat\FileRef;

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

    /** @return list<FileRef> oldest first, without their content */
    public function refsOf(Conversation $conversation): array
    {
        /* @var list<FileRef> */
        return $this->getEntityManager()
            ->createQuery(\sprintf('SELECT NEW %s(file.id, file.anthropicFileId, file.mediaType, file.filename) FROM %s file WHERE file.conversation = :conversation ORDER BY file.createdAt ASC, file.id ASC', FileRef::class, ConversationFile::class))
            ->setParameter('conversation', $conversation)
            ->getResult();
    }

    public function contentOf(FileRef $file): string
    {
        $metadata = $this->getClassMetadata();
        $content = $this->getEntityManager()->getConnection()->fetchOne(
            \sprintf('SELECT %s FROM %s WHERE %s = ?', $metadata->getColumnName('content'), $metadata->getTableName(), $metadata->getColumnName('id')),
            [$file->id],
        );

        return \is_resource($content) ? (string) stream_get_contents($content) : (string) $content;
    }

    public function rememberUpload(FileRef $file, string $anthropicFileId): void
    {
        $this->createQueryBuilder('file')
            ->update()
            ->set('file.anthropicFileId', ':anthropicFileId')
            ->where('file.id = :id')
            ->setParameter('anthropicFileId', $anthropicFileId)
            ->setParameter('id', $file->id)
            ->getQuery()
            ->execute();
    }

    /** @return list<array{conversation: int, anthropicFileId: string}> */
    public function anthropicFilesOfPurgeable(\DateTimeImmutable $deletedBefore, \DateTimeImmutable $untouchedBefore): array
    {
        return array_values(array_map(static fn (array $row): array => ['conversation' => (int) $row['conversationId'], 'anthropicFileId' => (string) $row['anthropicFileId']], $this->createQueryBuilder('file')
            ->select('conversation.id AS conversationId', 'file.anthropicFileId')
            ->innerJoin('file.conversation', 'conversation')
            ->where('file.anthropicFileId IS NOT NULL')
            ->andWhere('conversation.deletedAt < :deletedBefore OR conversation.updatedAt < :untouchedBefore')
            ->setParameter('deletedBefore', $deletedBefore)
            ->setParameter('untouchedBefore', $untouchedBefore)
            ->getQuery()
            ->getArrayResult()));
    }
}
