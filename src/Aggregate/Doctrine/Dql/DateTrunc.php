<?php

namespace Mibtech\FoundryBundle\Aggregate\Doctrine\Dql;

use Doctrine\ORM\Query\AST\Functions\FunctionNode;
use Doctrine\ORM\Query\AST\Node;
use Doctrine\ORM\Query\Parser;
use Doctrine\ORM\Query\SqlWalker;
use Doctrine\ORM\Query\TokenType;

/** DATE_TRUNC('month', o.createdAt) → date_trunc('month', o.created_at), Postgres's own rounding. */
final class DateTrunc extends FunctionNode
{
    private Node $unit;
    private Node|string $field;

    public function parse(Parser $parser): void
    {
        $parser->match(TokenType::T_IDENTIFIER);
        $parser->match(TokenType::T_OPEN_PARENTHESIS);
        $this->unit = $parser->StringPrimary();
        $parser->match(TokenType::T_COMMA);
        $this->field = $parser->ArithmeticPrimary();
        $parser->match(TokenType::T_CLOSE_PARENTHESIS);
    }

    public function getSql(SqlWalker $sqlWalker): string
    {
        return \sprintf('date_trunc(%s, %s)', $this->unit->dispatch($sqlWalker), $sqlWalker->walkArithmeticPrimary($this->field));
    }
}
