<?php

namespace Mibtech\FoundryBundle\Chat\Tool;

use ApiPlatform\Metadata\Operation;

/** The checks a list's `params` pass before a tool reads it, shared by query_collection and aggregate. */
final readonly class ListParameters
{
    public function __construct(
        private TreatedParameters $treated,
        private ToolError $error,
    ) {
    }

    /**
     * @param class-string $class
     * @param list<string> $declared the base keys the call may use
     */
    public function refusal(string $resource, string $class, Operation $collection, mixed $params, array $declared): ?ToolResult
    {
        if (!\is_array($params) || (array_is_list($params) && [] !== $params)) {
            return $this->error->invalidValue('params must be an object of filter names and values');
        }
        foreach ($params as $key => $value) {
            $key = (string) $key;
            if (!\in_array(substr($key, 0, strcspn($key, '[')), $declared, true)) {
                return $this->error->undeclaredParam($resource, $key, $this->usable($class, $collection, $declared));
            }
            if (null === $value) {
                return $this->error->invalidValue(\sprintf("parameter '%s' has a null value", $key));
            }
            $refused = $this->treated->refusedField($class, $collection, $key, $value);
            if (null !== $refused) {
                return $this->error->treatedField($resource, $key, $refused, $this->treated->isPseudonymized($class, $refused));
            }
        }

        return null;
    }

    /**
     * The filters that narrow a read, for a result above the reading bound.
     *
     * @param class-string $class
     * @param list<string> $declared
     */
    public function narrowing(string $class, Operation $collection, array $declared): string
    {
        return \sprintf('Narrow with filters (%s)', implode(', ', array_diff($this->usable($class, $collection, $declared), ResourceCatalog::PAGING_PARAMS, ['order'])));
    }

    /**
     * @param class-string $class
     * @param list<string> $declared
     *
     * @return list<string>
     */
    private function usable(string $class, Operation $collection, array $declared): array
    {
        return array_values(array_filter($declared, fn (string $key): bool => null === $this->treated->refusedField($class, $collection, $key)));
    }
}
