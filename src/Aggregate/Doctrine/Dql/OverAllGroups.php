<?php

namespace Mibtech\FoundryBundle\Aggregate\Doctrine\Dql;

use Doctrine\ORM\Query\AST\Functions\FunctionNode;
use Doctrine\ORM\Query\AST\Node;
use Doctrine\ORM\Query\Parser;
use Doctrine\ORM\Query\SqlWalker;
use Doctrine\ORM\Query\TokenType;

final class OverAllGroups extends FunctionNode
{
    private Node|string $expression;

    public function parse(Parser $parser): void
    {
        $parser->match(TokenType::T_IDENTIFIER);
        $parser->match(TokenType::T_OPEN_PARENTHESIS);
        $this->expression = $parser->SimpleArithmeticExpression();
        $parser->match(TokenType::T_CLOSE_PARENTHESIS);
    }

    public function getSql(SqlWalker $sqlWalker): string
    {
        $function = match (strtolower($this->name)) {
            'sum_over' => 'sum',
            'min_over' => 'min',
            'max_over' => 'max',
            default => throw new \LogicException(sprintf('%s is not registered as a window over all groups.', $this->name)),
        };

        return \sprintf('%s(%s) OVER ()', $function, $sqlWalker->walkSimpleArithmeticExpression($this->expression));
    }
}
