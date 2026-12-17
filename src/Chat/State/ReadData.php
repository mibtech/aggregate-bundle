<?php

namespace Mibtech\FoundryBundle\Chat\State;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class ReadData
{
    /**
     * @template T of object
     *
     * @param array<string, mixed> $context
     * @param class-string<T>      $class
     *
     * @return T
     */
    public static function of(array $context, string $class): object
    {
        $data = $context['read_data'] ?? null;

        return $data instanceof $class ? $data : throw new NotFoundHttpException();
    }
}
