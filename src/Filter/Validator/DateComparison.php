<?php

namespace Mibtech\FoundryBundle\Filter\Validator;

use Symfony\Component\Validator\Constraints as Assert;

// ComparisonFilter ignores a bare value and applies `between` to numbers only, so both are refused.
#[\Attribute]
final class DateComparison extends Assert\Compound
{
    public const array OPERATORS = ['gt', 'gte', 'lt', 'lte', 'ne'];

    protected function getConstraints(array $options): array
    {
        $date = new Assert\Optional(new Assert\AtLeastOneOf([new Assert\Date(), new Assert\DateTime(format: \DateTimeInterface::ATOM), new Assert\DateTime(format: \DateTimeInterface::RFC3339_EXTENDED)]));

        return [new Assert\Sequentially([
            new Assert\Type('array'),
            new Assert\Collection(fields: array_fill_keys(self::OPERATORS, $date)),
        ])];
    }
}
