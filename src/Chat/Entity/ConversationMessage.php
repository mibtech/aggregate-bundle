<?php

namespace Mibtech\FoundryBundle\Chat\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Mibtech\FoundryBundle\Chat\Enum\ConversationMessagePartType;
use Mibtech\FoundryBundle\Chat\Enum\ConversationMessageRole;
use Mibtech\FoundryBundle\Chat\Enum\ConversationMessageStatus;
use Mibtech\FoundryBundle\Chat\Repository\ConversationMessageRepository;

#[ORM\Entity(repositoryClass: ConversationMessageRepository::class)]
#[ORM\UniqueConstraint(name: 'conversation_message_client_reference_uniq', columns: ['conversation_id', 'client_reference'])]
class ConversationMessage
{
    public const string TOOL_AWAITING = 'input-available';

    public const string TOOL_DONE = 'output-available';

    public const string TOOL_FAILED = 'output-error';

    private const array TOOL_VALUES = ['input', 'output'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'messages')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Conversation $conversation;

    #[ORM\Column(enumType: ConversationMessageRole::class)]
    private ConversationMessageRole $role;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?self $parent = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?self $replaces = null;

    /** @var list<array<string, mixed>> */
    #[ORM\Column(type: Types::JSON)]
    private array $parts = [];

    /** @var list<array{tool: string, resource: string, url: string}> */
    #[ORM\Column(type: Types::JSON, options: ['default' => '[]'])]
    private array $reads = [];

    /** @var list<array<string, mixed>>|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $turnRecord = null;

    #[ORM\Column(nullable: true, enumType: ConversationMessageStatus::class)]
    private ?ConversationMessageStatus $status = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $errorCode = null;

    #[ORM\Embedded(columnPrefix: 'usage_')]
    private TokenSpend $usage;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $stopRequestedAt = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $startedAt = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $heartbeatAt = null;

    #[ORM\Column(nullable: true)]
    private ?string $clientReference = null;

    /** @var array{locale: string, timezone: string, query?: ?string}|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $context = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $modelText = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    private function __construct(Conversation $conversation, ConversationMessageRole $role, \DateTimeImmutable $now)
    {
        $this->conversation = $conversation;
        $this->role = $role;
        $this->createdAt = $now;
        $this->usage = new TokenSpend();
        $this->parent = $conversation->getActiveLeaf();
        $conversation->append($this);
    }

    /**
     * @param array{locale: string, timezone: string, query?: ?string} $context
     */
    public static function fromPerson(Conversation $conversation, string $text, ?string $clientReference, array $context, \DateTimeImmutable $now): self
    {
        $message = new self($conversation, ConversationMessageRole::User, $now);
        $message->parts = [['type' => ConversationMessagePartType::Text->value, 'text' => $text]];
        $message->clientReference = $clientReference;
        $message->context = $context;

        return $message;
    }

    public static function answerTo(Conversation $conversation, \DateTimeImmutable $now): self
    {
        return new self($conversation, ConversationMessageRole::Assistant, $now);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getConversation(): Conversation
    {
        return $this->conversation;
    }

    public function getParent(): ?self
    {
        return $this->parent;
    }

    /** For an answer: the version it was made to replace, itself or through its edited question. */
    public function getReplacedVersion(): ?self
    {
        return $this->replaces ?? $this->parent?->replaces;
    }

    public function replacing(self $sibling): void
    {
        $this->replaces = $sibling;
    }

    public function getRole(): ConversationMessageRole
    {
        return $this->role;
    }

    /** @return list<array<string, mixed>> */
    public function getParts(): array
    {
        return array_map(static fn (array $part): array => self::forApi(self::readPart($part)), $this->parts);
    }

    /** @return list<array<string, mixed>> */
    public function getPartsAsSent(): array
    {
        return array_map(self::readPart(...), $this->parts);
    }

    public function getText(): string
    {
        return implode('', array_column($this->parts, 'text'));
    }

    /** @return list<array<string, mixed>>|null */
    public function getTurnRecord(): ?array
    {
        return $this->turnRecord;
    }

    /** @return array<string, mixed>|null */
    public function proposalPart(string $reference): ?array
    {
        foreach ($this->parts as $part) {
            if (ConversationMessagePartType::Proposal->value === $part['type'] && $reference === ($part['id'] ?? null)) {
                return $part;
            }
        }

        return null;
    }

    public function getStatus(): ?ConversationMessageStatus
    {
        return $this->status;
    }

    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }

    /**
     * @param list<array<string, mixed>>                               $parts
     * @param list<array<string, mixed>>                               $turnRecord
     * @param list<array{tool: string, resource: string, url: string}> $reads
     */
    public function finish(ConversationMessageStatus $status, ?string $errorCode, array $parts, array $turnRecord, TokenSpend $usage, array $reads = []): void
    {
        if ((ConversationMessageStatus::Failed === $status) !== (null !== $errorCode)) {
            throw new \LogicException('An answer has an error code exactly when it failed.');
        }
        $this->usage = $this->usage->addCost($usage)->withContext($usage->context);
        if (null !== $this->status) {
            return;
        }

        $this->status = $status;
        $this->errorCode = $errorCode;
        $this->parts = array_map(self::storedPart(...), $parts);
        $this->turnRecord = $turnRecord;
        $this->reads = $reads;
    }

    /** @return list<array{tool: string, resource: string, url: string}> */
    public function getReads(): array
    {
        return $this->reads;
    }

    public function awaitsClient(): bool
    {
        return ConversationMessageStatus::AwaitingClient === $this->status;
    }

    /** @return list<array{toolCallId: string, toolName: string, input: array<string, mixed>}> */
    public function pendingToolCalls(): array
    {
        return array_values(array_map(
            static fn (array $part): array => ['toolCallId' => (string) $part['toolCallId'], 'toolName' => (string) $part['toolName'], 'input' => (array) $part['input']],
            array_filter(array_map(static fn (array $part): array => self::readPart($part, objects: false), $this->parts), static fn (array $part): bool => self::isPendingToolCall($part)),
        ));
    }

    /** @return list<string> */
    public function pendingToolCallIds(): array
    {
        return array_column($this->pendingToolCalls(), 'toolCallId');
    }

    public function resume(): void
    {
        if ($this->awaitsClient()) {
            $this->status = null;
            $this->startedAt = null;
            $this->heartbeatAt = null;
        }
    }

    public function abandonClientCalls(string $notRun): void
    {
        if (!$this->awaitsClient()) {
            return;
        }

        $this->status = ConversationMessageStatus::Interrupted;
        $this->parts = self::withPendingCallsNotRun($this->parts, $notRun);
    }

    /**
     * @param list<array<string, mixed>> $parts
     *
     * @return list<array<string, mixed>>
     */
    public static function withPendingCallsNotRun(array $parts, string $notRun): array
    {
        return array_map(static fn (array $part): array => self::isPendingToolCall($part) ? self::settled($part, null, $notRun) : $part, $parts);
    }

    /**
     * @param array<string, mixed> $part
     *
     * @return array<string, mixed>
     */
    public static function settled(array $part, mixed $output, ?string $errorText): array
    {
        return (null === $errorText ? ['state' => self::TOOL_DONE, 'output' => $output] : ['state' => self::TOOL_FAILED, 'errorText' => $errorText]) + $part;
    }

    public function start(\DateTimeImmutable $now): void
    {
        $this->startedAt ??= $now;
        $this->heartbeatAt = $now;
    }

    public function isStarted(): bool
    {
        return null !== $this->startedAt;
    }

    public function isLost(\DateTimeImmutable $staleBefore): bool
    {
        return null === $this->status && null !== $this->heartbeatAt && $this->heartbeatAt < $staleBefore;
    }

    /**
     * @param list<array<string, mixed>>                               $parts what its lost run had streamed, as sent
     * @param list<array{tool: string, resource: string, url: string}> $reads
     */
    public function lose(string $errorCode, array $parts, array $reads, string $notRun, \DateTimeImmutable $now): void
    {
        if (null === $this->status) {
            $this->stopRequestedAt ??= $now;
            $this->status = ConversationMessageStatus::Failed;
            $this->errorCode = $errorCode;
            $this->parts = array_map(self::storedPart(...), self::withPendingCallsNotRun($parts, $notRun));
            $this->reads = $reads;
        }
    }

    public function charge(TokenSpend $usage): void
    {
        $this->usage = $this->usage->addCost($usage);
    }

    public function getUsage(): TokenSpend
    {
        return $this->usage;
    }

    public function getStopRequestedAt(): ?\DateTimeImmutable
    {
        return $this->stopRequestedAt;
    }

    public function requestStop(\DateTimeImmutable $now): void
    {
        if (null === $this->status && ConversationMessageRole::Assistant === $this->role) {
            $this->stopRequestedAt ??= $now;
        }
    }

    public function getClientReference(): ?string
    {
        return $this->clientReference;
    }

    /** @return array{query: string}|null */
    public function getContext(): ?array
    {
        $query = $this->context['query'] ?? null;

        return null === $query ? null : ['query' => $query];
    }

    /** @return array{locale: string, timezone: string, query?: ?string} */
    public function getSentContext(): array
    {
        return $this->context ?? throw new \LogicException('Only a question carries a context.');
    }

    public function getLocale(): ?string
    {
        return $this->context['locale'] ?? null;
    }

    public function getModelText(): ?string
    {
        return $this->modelText;
    }

    public function sentToModelAs(string $modelText): void
    {
        $this->modelText = $modelText;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * The column decodes to arrays, where an empty object and an empty list look alike, so a
     * tool's values are also kept as JSON text; the raw keys stay for a release that reads them.
     *
     * @param array<string, mixed> $part
     *
     * @return array<string, mixed>
     */
    private static function storedPart(array $part): array
    {
        if (ConversationMessagePartType::DynamicTool->value !== $part['type']) {
            return $part;
        }
        foreach (self::TOOL_VALUES as $key) {
            if (\array_key_exists($key, $part)) {
                $part[$key.'Json'] = json_encode($part[$key], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION);
            }
        }

        return $part;
    }

    /**
     * @param array<string, mixed> $part
     *
     * @return array<string, mixed>
     */
    private static function readPart(array $part, bool $objects = true): array
    {
        if (ConversationMessagePartType::DynamicTool->value !== $part['type']) {
            return $part;
        }
        foreach (self::TOOL_VALUES as $key) {
            if (\is_string($part[$key.'Json'] ?? null)) {
                $part[$key] = json_decode($part[$key.'Json'], !$objects, flags: \JSON_THROW_ON_ERROR);
            }
            unset($part[$key.'Json']);
        }
        if ($objects && [] === ($part['input'] ?? null)) {
            $part['input'] = new \stdClass();
        }

        return $part;
    }

    /** The group-based serializer drops a stdClass's properties; an empty ArrayObject is kept as {} by PRESERVE_EMPTY_OBJECTS. */
    private static function forApi(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $properties = get_object_vars($value);

            return [] === $properties ? new \ArrayObject() : array_map(self::forApi(...), $properties);
        }

        return \is_array($value) ? array_map(self::forApi(...), $value) : $value;
    }

    /**
     * @param array<string, mixed> $part
     */
    private static function isPendingToolCall(array $part): bool
    {
        return ConversationMessagePartType::DynamicTool->value === $part['type'] && self::TOOL_AWAITING === $part['state'];
    }
}
