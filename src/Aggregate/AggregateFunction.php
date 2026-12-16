<?php

namespace Mibtech\AggregateBundle\Aggregate;

enum AggregateFunction: string
{
    case Sum = 'sum';
    case Avg = 'avg';
    case Min = 'min';
    case Max = 'max';
    case Distinct = 'distinct';
    case Count = 'count';

    /** The functions a call may ask for, in the precedence the default sort follows. */
    public const array ASKABLE = [self::Sum, self::Avg, self::Min, self::Max, self::Distinct];

    public function dql(string $expression): string
    {
        return match ($this) {
            self::Sum => sprintf('SUM(%s)', $expression),
            self::Avg => sprintf('AVG(%s)', $expression),
            self::Min => sprintf('MIN(%s)', $expression),
            self::Max => sprintf('MAX(%s)', $expression),
            self::Distinct => sprintf('COUNT(DISTINCT %s)', $expression),
            self::Count => sprintf('COUNT(%s)', $expression),
        };
    }

    public function overAllGroupsDql(string $expression): string
    {
        return match ($this) {
            self::Sum, self::Count => sprintf('SUM_OVER(%s)', $this->dql($expression)),
            self::Min => sprintf('MIN_OVER(%s)', $this->dql($expression)),
            self::Max => sprintf('MAX_OVER(%s)', $this->dql($expression)),
            self::Avg => sprintf('SUM_OVER(SUM(%1$s)) / SUM_OVER(COUNT(%1$s))', $expression),
            self::Distinct => throw new \LogicException('A distinct count is not additive over groups.'),
        };
    }
}
