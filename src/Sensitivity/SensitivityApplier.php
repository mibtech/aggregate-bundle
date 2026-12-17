<?php

namespace Mibtech\FoundryBundle\Sensitivity;

final readonly class SensitivityApplier
{
    public function __construct(
        private PseudonymService $pseudonymService,
    ) {
    }

    public function apply(mixed $value, Treatment $treatment): mixed
    {
        return match ($treatment) {
            Treatment::Pseudonymize => match (true) {
                null === $value, '' === $value => $value,
                \is_scalar($value) => $this->pseudonymService->pseudonymize((string) $value),
                default => throw new \LogicException(\sprintf('Cannot pseudonymize a %s; #[Sensitive(Pseudonymize)] needs a scalar value.', get_debug_type($value))),
            },
            Treatment::Hidden => throw new \LogicException('Hidden treatment must be handled out-of-band (field removed before this service is called)'),
        };
    }
}
