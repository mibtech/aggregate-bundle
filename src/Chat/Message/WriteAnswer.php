<?php

namespace Mibtech\FoundryBundle\Chat\Message;

use Mibtech\FoundryBundle\Chat\Dto\ClientToolDeclaration;
use Mibtech\FoundryBundle\Chat\Dto\ClientToolOutput;

/**
 * Dispatched in the transaction that stores the answer, so an answer is never queued without
 * its job. A redelivery of an answer already started is a no-op.
 */
final readonly class WriteAnswer
{
    /**
     * @param string                      $locale        the language the answer is written in
     * @param string                      $requestLocale the language of the person's request, for what the API says on the way
     * @param list<ClientToolDeclaration> $clientTools
     * @param list<ClientToolOutput>      $toolOutputs
     */
    public function __construct(
        public int $answerId,
        public string $locale,
        public string $requestLocale,
        public array $clientTools,
        public array $toolOutputs,
    ) {
    }
}
