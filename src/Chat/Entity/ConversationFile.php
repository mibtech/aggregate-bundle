<?php

namespace Mibtech\FoundryBundle\Chat\Entity;

use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\Response as OpenApiResponse;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Mibtech\FoundryBundle\Chat\ChatAccess;
use Mibtech\FoundryBundle\Chat\Repository\ConversationFileRepository;
use Mibtech\FoundryBundle\Chat\State\ConversationFileProvider;

#[ORM\Entity(repositoryClass: ConversationFileRepository::class)]
#[Get(
    description: self::DOWNLOAD_DESCRIPTION,
    openapi: new OpenApiOperation(
        responses: [
            '200' => new OpenApiResponse('The file\'s bytes, as an attachment, in the type read from its content.', new \ArrayObject(['application/octet-stream' => ['schema' => ['type' => 'string', 'format' => 'binary']]])),
            '404' => new OpenApiResponse('No such file in your conversations.'),
        ],
        summary: 'Download a file of one of your conversations',
        description: self::DOWNLOAD_DESCRIPTION,
    ),
    outputFormats: ['binary' => ['application/octet-stream']],
    security: ChatAccess::GRANTED,
    provider: ConversationFileProvider::class,
)]
class ConversationFile
{
    private const string DOWNLOAD_DESCRIPTION = 'Download a file of one of your conversations, as a message\'s `file` part names it in `url`: one you attached, or one the chat created. Another person\'s file, or one of a deleted conversation, is not found.';

    #[ORM\Id]
    #[ORM\Column(length: 32)]
    private string $id;

    #[ORM\ManyToOne(inversedBy: 'files')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Conversation $conversation;

    #[ORM\Column]
    private string $filename;

    #[ORM\Column(length: 128)]
    private string $mediaType;

    #[ORM\Column]
    private int $size;

    /** @var string|resource */
    #[ORM\Column(type: Types::BLOB)]
    private mixed $content;

    #[ORM\Column(nullable: true)]
    private ?string $anthropicFileId;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(Conversation $conversation, string $filename, string $mediaType, string $content, ?string $anthropicFileId, \DateTimeImmutable $now)
    {
        $this->id = bin2hex(random_bytes(16));
        $this->conversation = $conversation;
        $this->filename = $filename;
        $this->mediaType = $mediaType;
        $this->size = \strlen($content);
        $this->content = $content;
        $this->anthropicFileId = $anthropicFileId;
        $this->createdAt = $now;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getConversation(): Conversation
    {
        return $this->conversation;
    }

    public function getFilename(): string
    {
        return $this->filename;
    }

    public function getMediaType(): string
    {
        return $this->mediaType;
    }

    public function getSize(): int
    {
        return $this->size;
    }

    public function getContent(): string
    {
        if (\is_resource($this->content)) {
            $this->content = (string) stream_get_contents($this->content, offset: 0);
        }

        return \is_string($this->content) ? $this->content : '';
    }

    public function getAnthropicFileId(): ?string
    {
        return $this->anthropicFileId;
    }

    public function sentToAnthropicAs(string $fileId): void
    {
        $this->anthropicFileId = $fileId;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
