<?php

namespace Mibtech\FoundryBundle\Chat\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Mibtech\FoundryBundle\Chat\Entity\ConversationFile;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * The file as an attachment, never shown in place: a file the model created, or a person sent,
 * could hold HTML or a script, and the API's origin must not run it.
 *
 * @implements ProviderInterface<Response>
 */
final readonly class ConversationFileProvider implements ProviderInterface
{
    /**
     * @param ProviderInterface<object> $items
     */
    public function __construct(private ProviderInterface $items)
    {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?Response
    {
        $file = $this->items->provide($operation, $uriVariables, $context);
        if (!$file instanceof ConversationFile) {
            return null;
        }

        $fallback = (string) preg_replace('/[^\x20-\x7E]|[%\/\\\\"]/', '_', $file->getFilename());

        return new Response($file->getContent(), Response::HTTP_OK, [
            'Content-Type' => $file->getMediaType(),
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $file->getFilename(), $fallback),
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
