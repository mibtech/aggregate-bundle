<?php

namespace Mibtech\FoundryBundle\Chat\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Mibtech\FoundryBundle\Chat\ConversationBusy;
use Mibtech\FoundryBundle\Chat\Repository\ConversationRepository;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity(repositoryClass: ConversationRepository::class)]
#[ORM\Index(name: 'conversation_owner_list_idx', columns: ['user_id', 'deleted_at', 'updated_at'])]
#[ORM\Index(name: 'conversation_deleted_at_idx', columns: ['deleted_at'])]
#[ORM\Index(name: 'conversation_updated_at_idx', columns: ['updated_at'])]
class Conversation
{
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
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $deletedAt = null;

    /** @var Collection<int, ConversationMessage> */
    #[ORM\OneToMany(targetEntity: ConversationMessage::class, mappedBy: 'conversation')]
    #[ORM\OrderBy(['id' => 'ASC'])]
    private Collection $messages;

    public function __construct(UserInterface $user, \DateTimeImmutable $now)
    {
        $this->user = $user;
        $this->createdAt = $now;
        $this->updatedAt = $now;
        $this->messages = new ArrayCollection();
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

    private static function isAtOrBefore(ConversationMessage $message, ?int $boundary): bool
    {
        return null !== $boundary && null !== $message->getId() && $message->getId() <= $boundary;
    }
}
