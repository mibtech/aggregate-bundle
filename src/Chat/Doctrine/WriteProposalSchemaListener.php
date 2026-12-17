<?php

namespace Mibtech\FoundryBundle\Chat\Doctrine;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ColumnEditor;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Mibtech\FoundryBundle\Chat\Entity\Conversation;

/**
 * Proposals are written through DBAL only, so no entity maps their table: a refused write closes the
 * entity manager and its outcome must still be stored, and no flush may carry a dry run's changes.
 */
final class WriteProposalSchemaListener
{
    public const string TABLE = 'write_proposal';

    public function postGenerateSchema(GenerateSchemaEventArgs $args): void
    {
        $em = $args->getEntityManager();
        $user = $em->getClassMetadata($em->getClassMetadata(Conversation::class)->getAssociationTargetClass('user'));
        $userIdType = $user->getTypeOfField($user->getSingleIdentifierFieldName()) ?? Types::INTEGER;

        $table = Table::editor()
            ->setUnquotedName(self::TABLE)
            ->setColumns(
                self::column('id', Types::INTEGER)->setAutoincrement(true)->create(),
                self::column('reference', Types::STRING)->setLength(32)->create(),
                self::column('user_id', $userIdType)->create(),
                self::column('operation', Types::STRING)->setLength(100)->create(),
                self::column('target', Types::STRING)->setLength(255)->setNotNull(false)->create(),
                self::column('payload', Types::JSON)->create(),
                self::column('fingerprint', Types::STRING)->setLength(64)->setNotNull(false)->create(),
                self::column('status', Types::STRING)->setLength(10)->create(),
                self::column('outcome', Types::JSON)->setNotNull(false)->create(),
                self::column('created_at', Types::DATETIME_IMMUTABLE)->create(),
                self::column('expires_at', Types::DATETIME_IMMUTABLE)->create(),
            )
            ->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create())
            ->addIndex(Index::editor()->setUnquotedName('uniq_write_proposal_reference')->setType(IndexType::UNIQUE)->setUnquotedColumnNames('reference')->create())
            ->addIndex(Index::editor()->setUnquotedName('idx_write_proposal_expires_at')->setUnquotedColumnNames('expires_at')->create())
            ->create();

        $args->setSchema($args->getSchema()->edit()->addTable($table)->create());
    }

    /** @param non-empty-string $name */
    private static function column(string $name, string $type): ColumnEditor
    {
        return Column::editor()->setUnquotedName($name)->setTypeName($type);
    }
}
