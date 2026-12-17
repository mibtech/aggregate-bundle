<?php

namespace Mibtech\FoundryBundle\Chat\Tool;

use ApiPlatform\Metadata\Operation;
use Mibtech\FoundryBundle\Filter\EnumFilter;

/** The filters of a list the chat may use, as the list declares them. */
final readonly class FilterDescriber
{
    public function __construct(
        private TreatedParameters $treated,
    ) {
    }

    /**
     * @param class-string $class
     *
     * @return list<array{name: string, description?: string, values?: list<mixed>}>
     */
    public function of(string $class, Operation $collection): array
    {
        $filters = [];
        foreach ($collection->getParameters() ?? [] as $key => $parameter) {
            $key = (string) $key;
            if (false === $parameter->getHydra() || 'order' === substr($key, 0, strcspn($key, '[')) || null !== $this->treated->refusedField($class, $collection, $key)) {
                continue;
            }

            $filter = ['name' => $key];
            if (null !== $parameter->getDescription()) {
                $filter['description'] = $parameter->getDescription();
            }
            $values = $parameter->getSchema()['enum'] ?? null;
            if (null === $values && $parameter->getFilter() instanceof EnumFilter) {
                $values = array_column($parameter->getFilter()->enum::cases(), 'value');
            }
            if (\is_array($values)) {
                $filter['values'] = array_values($values);
            }
            $filters[] = $filter;
        }

        return $filters;
    }
}
