<?php

namespace Mibtech\FoundryBundle\Chat\Write;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * A proposal runs the operation's route up to its processor and stops there: reading, deserializing,
 * validating and the security checks run as on a real write, and the processor, the only step that
 * persists, dispatches or calls out, is skipped. Marked on the request attributes, never a header,
 * so nothing outside the process can ask for one.
 *
 * @implements ProcessorInterface<mixed, mixed>
 */
final readonly class DryRun implements ProcessorInterface
{
    public const string ATTRIBUTE = '_mibtech_foundry_dry_run';

    /** @param ProcessorInterface<mixed, mixed> $inner */
    public function __construct(
        private ProcessorInterface $inner,
    ) {
    }

    public static function isOn(mixed $request): bool
    {
        return $request instanceof Request && true === $request->attributes->get(self::ATTRIBUTE);
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if (self::isOn($context['request'] ?? null)) {
            return $data;
        }

        return $this->inner->process($data, $operation, $uriVariables, $context);
    }
}
