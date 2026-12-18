<?php

namespace Mibtech\FoundryBundle\Chat\Entity;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\Response as OpenApiResponse;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Mibtech\FoundryBundle\Chat\ChatAccess;
use Mibtech\FoundryBundle\Chat\ConversationBusy;
use Mibtech\FoundryBundle\Chat\Dto\ConversationRenameInput;
use Mibtech\FoundryBundle\Chat\Repository\ConversationRepository;
use Mibtech\FoundryBundle\Chat\State\ConversationDeleteProcessor;
use Mibtech\FoundryBundle\Chat\State\ConversationRenameProcessor;
use Mibtech\FoundryBundle\Chat\State\ConversationStreamProvider;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;

#[ORM\Entity(repositoryClass: ConversationRepository::class)]
#[ORM\Index(name: 'conversation_owner_list_idx', columns: ['user_id', 'deleted_at', 'updated_at'])]
#[ORM\Index(name: 'conversation_deleted_at_idx', columns: ['deleted_at'])]
#[ORM\Index(name: 'conversation_updated_at_idx', columns: ['updated_at'])]
#[GetCollection(
    description: 'Your chat conversations, most recent activity first. A conversation is erased `retention_days` after its last message, and a deleted one `purge_days` after its deletion.',
    security: ChatAccess::GRANTED,
    normalizationContext: ['groups' => [self::READ], 'skip_null_values' => false],
    order: ['updatedAt' => 'DESC'],
)]
#[Get(
    description: 'One of your conversations with its messages in order. Another person\'s conversation, or a deleted one, is not found.',
    security: ChatAccess::GRANTED,
    normalizationContext: ['groups' => [self::READ, 'conversation:get', ConversationMessage::READ], 'skip_null_values' => false, AbstractObjectNormalizer::PRESERVE_EMPTY_OBJECTS => true],
)]
#[Get(
    uriTemplate: '/conversations/{id}/stream',
    description: self::STREAM_DESCRIPTION,
    openapi: new OpenApiOperation(
        responses: [
            '200' => new OpenApiResponse('The answer being written, one server-sent event per part from its start (or after `Last-Event-ID`), then live, ending with `data: [DONE]`.', new \ArrayObject(['text/event-stream' => ['schema' => ['type' => 'string']]])),
            '204' => new OpenApiResponse('No answer is being written in this conversation.'),
        ],
        summary: 'Follow the answer being written',
        description: self::STREAM_DESCRIPTION,
    ),
    outputFormats: ['sse' => ['text/event-stream']],
    security: ChatAccess::GRANTED,
    provider: ConversationStreamProvider::class,
    name: 'mibtech_foundry_conversation_stream',
)]
#[Patch(
    description: 'Rename one of your conversations; a title you set is never replaced by a generated one.',
    security: ChatAccess::GRANTED,
    normalizationContext: ['groups' => [self::READ], 'skip_null_values' => false],
    denormalizationContext: ['allow_extra_attributes' => false],
    input: ConversationRenameInput::class,
    processor: ConversationRenameProcessor::class,
)]
#[Delete(
    description: 'Delete one of your conversations: it leaves your list at once and is erased `purge_days` later.',
    security: ChatAccess::GRANTED,
    processor: ConversationDeleteProcessor::class,
)]
class Conversation
{
    public const string READ = 'conversation:read';

    private const string STREAM_DESCRIPTION = 'Follow the answer being written in one of your conversations, as `POST /conversation_messages` streams it: the AI SDK\'s resume. The parts already written are replayed, then the rest follows live; `204` when no answer is being written.';

    public const string DEFAULT_AGENT = 'default';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: UserInterface::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private UserInterface $user;

    #[ORM\Column(length: 64, options: ['default' => self::DEFAULT_AGENT])]
    private string $agent = self::DEFAULT_AGENT;

    #[ORM\Column(nullable: true)]
    #[Groups([self::READ])]
    #[ApiProperty(description: 'Null until a title is generated after the first answer, or the person sets one.')]
    private ?string $title = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $titleLocked = false;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $summary = null;

    #[ORM\Column(nullable: true)]
    private ?int $summaryUpToMessageId = null;

    #[ORM\Column(nullable: true)]
    private ?int $clearedUpToMessageId = null;

    #[ORM\OneToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?ConversationMessage $activeAnswer = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $activeSince = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?ConversationMessage $activeLeaf = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    #[Groups([self::READ])]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    #[Groups([self::READ])]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $deletedAt = null;

    /** @var Collection<int, ConversationMessage> */
    #[ORM\OneToMany(targetEntity: ConversationMessage::class, mappedBy: 'conversation')]
    #[ORM\OrderBy(['id' => 'ASC'])]
    private Collection $messages;

    /** @var Collection<int, ConversationFile> */
    #[ORM\OneToMany(targetEntity: ConversationFile::class, mappedBy: 'conversation')]
    #[ORM\OrderBy(['createdAt' => 'ASC'])]
    private Collection $files;

    #[ORM\Column(nullable: true)]
    private ?string $containerId = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $containerExpiresAt = null;

    public function __construct(UserInterface $user, \DateTimeImmutable $now)
    {
        $this->user = $user;
        $this->createdAt = $now;
        $this->updatedAt = $now;
        $this->messages = new ArrayCollection();
        $this->files = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): UserInterface
    {
        return $this->user;
    }

    public function getAgent(): string
    {
        return $this->agent;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function rename(string $title): void
    {
        $this->title = $title;
        $this->titleLocked = true;
    }

    public function isTitleLocked(): bool
    {
        return $this->titleLocked;
    }

    public function setGeneratedTitle(string $title): void
    {
        if (!$this->titleLocked) {
            $this->title = $title;
            $this->titleLocked = true;
        }
    }

    public function keepTitle(): void
    {
        $this->titleLocked = true;
    }

    public function getSummary(): ?string
    {
        return $this->summary;
    }

    public function getSummaryUpToMessageId(): ?int
    {
        return $this->summaryUpToMessageId;
    }

    public function summarize(string $summary, int $upToMessageId): void
    {
        $this->summary = $summary;
        $this->summaryUpToMessageId = $upToMessageId;
    }

    public function getClearedUpToMessageId(): ?int
    {
        return $this->clearedUpToMessageId;
    }

    public function summaryCovers(ConversationMessage $message): bool
    {
        return self::isAtOrBefore($message, $this->summaryUpToMessageId);
    }

    public function hasClearedResultsOf(ConversationMessage $message): bool
    {
        return self::isAtOrBefore($message, $this->clearedUpToMessageId);
    }

    public function clearToolResultsUpTo(int $messageId): void
    {
        $this->clearedUpToMessageId = $messageId;
    }

    /**
     * @throws ConversationBusy
     */
    public function startAnswer(ConversationMessage $answer, \DateTimeImmutable $now): void
    {
        if (null !== $this->activeAnswer) {
            throw new ConversationBusy((int) $this->activeAnswer->getId());
        }

        $this->activeAnswer = $answer;
        $this->activeSince = $now;
    }

    public function endAnswer(ConversationMessage $answer): void
    {
        if ($this->activeAnswer === $answer) {
            $this->activeAnswer = null;
            $this->activeSince = null;
        }
    }

    public function getAwaitingAnswer(): ?ConversationMessage
    {
        return true === $this->activeLeaf?->awaitsClient() ? $this->activeLeaf : null;
    }

    public function getActiveLeaf(): ?ConversationMessage
    {
        return $this->activeLeaf;
    }

    public function append(ConversationMessage $message): void
    {
        $this->messages->add($message);
        $this->activeLeaf = $message;
    }

    /**
     * A summary or a clearing whose boundary left the thread no longer describes it.
     *
     * @return list<ConversationMessage> the messages that left the thread
     */
    public function follow(?ConversationMessage $leaf): array
    {
        $before = $this->getThread();
        $this->activeLeaf = $leaf;
        $thread = $this->getThread();
        $onThread = array_map(static fn (ConversationMessage $message): ?int => $message->getId(), $thread);
        if (!\in_array($this->summaryUpToMessageId, $onThread, true)) {
            $this->summary = null;
            $this->summaryUpToMessageId = null;
        }
        if (!\in_array($this->clearedUpToMessageId, $onThread, true)) {
            $this->clearedUpToMessageId = null;
        }

        return array_values(array_filter($before, static fn (ConversationMessage $message): bool => !\in_array($message, $thread, true)));
    }

    /** @return list<ConversationMessage> */
    #[Groups(['conversation:get'])]
    #[SerializedName('messages')]
    public function getThread(): array
    {
        $this->messages->toArray(); // one query loads every parent the walk reads
        $thread = [];
        for ($message = $this->activeLeaf; null !== $message; $message = $message->getParent()) {
            $thread[] = $message;
        }

        return array_reverse($thread);
    }

    public function newestLeafUnder(ConversationMessage $message): ConversationMessage
    {
        $children = $this->childrenOf($message);

        return [] === $children ? $message : $this->newestLeafUnder(end($children));
    }

    /** @return list<ConversationMessage> oldest first */
    public function childrenOf(?ConversationMessage $parent): array
    {
        return array_values(array_filter($this->messages->toArray(), static fn (ConversationMessage $message): bool => $message->getParent() === $parent));
    }

    public function getActiveAnswer(): ?ConversationMessage
    {
        return $this->activeAnswer;
    }

    #[Groups([self::READ])]
    #[ApiProperty(description: 'The answer being written in this conversation, queued or running, to follow at its `/stream`; null when none is.', readableLink: false)]
    public function getRunningAnswer(): ?ConversationMessage
    {
        return $this->activeAnswer;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function touch(\DateTimeImmutable $now): void
    {
        $this->updatedAt = $now;
    }

    public function getDeletedAt(): ?\DateTimeImmutable
    {
        return $this->deletedAt;
    }

    public function delete(\DateTimeImmutable $now): void
    {
        $this->deletedAt = $now;
    }

    /** @return Collection<int, ConversationMessage> */
    public function getMessages(): Collection
    {
        return $this->messages;
    }

    /** @return list<ConversationFile> */
    public function getFiles(): array
    {
        return array_values($this->files->toArray());
    }

    public function attach(ConversationFile $file): void
    {
        $this->files->add($file);
    }

    /** The code-execution container the model last used, while it lives: the files it holds stay for the next call. */
    public function getContainer(\DateTimeImmutable $now): ?string
    {
        return null !== $this->containerExpiresAt && $this->containerExpiresAt > $now ? $this->containerId : null;
    }

    public function useContainer(?string $id, ?\DateTimeImmutable $expiresAt): void
    {
        $this->containerId = $id;
        $this->containerExpiresAt = $expiresAt;
    }

    private static function isAtOrBefore(ConversationMessage $message, ?int $boundary): bool
    {
        return null !== $boundary && null !== $message->getId() && $message->getId() <= $boundary;
    }
}
