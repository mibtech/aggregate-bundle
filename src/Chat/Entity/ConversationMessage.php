<?php

namespace Mibtech\FoundryBundle\Chat\Entity;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\Response as OpenApiResponse;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Mibtech\FoundryBundle\Chat\ChatAccess;
use Mibtech\FoundryBundle\Chat\Dto\ApplyProposalInput;
use Mibtech\FoundryBundle\Chat\Dto\ConversationMessageInput;
use Mibtech\FoundryBundle\Chat\Dto\RegenerateInput;
use Mibtech\FoundryBundle\Chat\Enum\ConversationMessagePartType;
use Mibtech\FoundryBundle\Chat\Enum\ConversationMessageRole;
use Mibtech\FoundryBundle\Chat\Enum\ConversationMessageStatus;
use Mibtech\FoundryBundle\Chat\Repository\ConversationMessageRepository;
use Mibtech\FoundryBundle\Chat\State\ApplyProposalProcessor;
use Mibtech\FoundryBundle\Chat\State\RegenerateProcessor;
use Mibtech\FoundryBundle\Chat\State\SelectMessageProcessor;
use Mibtech\FoundryBundle\Chat\State\SendMessageProcessor;
use Mibtech\FoundryBundle\Chat\State\StopMessageProcessor;
use Mibtech\FoundryBundle\Chat\Write\WriteOperation;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;

#[ORM\Entity(repositoryClass: ConversationMessageRepository::class)]
#[ORM\UniqueConstraint(name: 'conversation_message_client_reference_uniq', columns: ['conversation_id', 'client_reference'])]
#[Get(
    description: 'One of your messages. An answer still being written has no status yet: read it again until it has one.',
    security: ChatAccess::GRANTED,
    normalizationContext: ['groups' => [self::READ], 'skip_null_values' => false, AbstractObjectNormalizer::PRESERVE_EMPTY_OBJECTS => true],
)]
#[Post(
    description: self::SEND_DESCRIPTION,
    openapi: new OpenApiOperation(
        responses: [
            '200' => new OpenApiResponse('The answer, one server-sent event per part, ending with `data: [DONE]`.', new \ArrayObject(['text/event-stream' => ['schema' => ['type' => 'string']]])),
            '409' => new OpenApiResponse('`chat.message_in_progress`: an answer is in progress on this conversation, or this `clientReference` was already sent; `message` names it. `chat.no_pending_tool_call`: `toolOutputs` were sent but no answer of the conversation awaits them.'),
            '422' => new OpenApiResponse('A validation problem, or `chat.tool_outputs_mismatch`: `toolOutputs` must hold exactly one output per call the answer awaits.'),
            '429' => new OpenApiResponse('`chat.personal_budget_exhausted` or `chat.budget_exhausted`: your monthly chat budget, or everyone\'s, is spent.'),
        ],
        summary: 'Send a message to the chat',
        description: self::SEND_DESCRIPTION,
    ),
    status: 200,
    outputFormats: ['sse' => ['text/event-stream']],
    security: ChatAccess::GRANTED,
    denormalizationContext: ['groups' => [self::CREATE], 'allow_extra_attributes' => false],
    input: ConversationMessageInput::class,
    processor: SendMessageProcessor::class,
)]
#[Post(
    uriTemplate: '/conversation_messages/{id}/stop',
    status: 200,
    description: 'Stop one of your answers being written: no further tool runs, what was written is kept and the answer ends interrupted; a queued answer ends at once. A message already final is returned unchanged.',
    security: ChatAccess::GRANTED,
    normalizationContext: ['groups' => [self::READ], 'skip_null_values' => false, AbstractObjectNormalizer::PRESERVE_EMPTY_OBJECTS => true],
    input: false,
    read: true,
    processor: StopMessageProcessor::class,
    name: 'mibtech_foundry_conversation_message_stop',
)]
#[Post(
    uriTemplate: '/conversation_messages/{id}/regenerate',
    description: self::REGENERATE_DESCRIPTION,
    openapi: new OpenApiOperation(
        responses: [
            '200' => new OpenApiResponse('The new answer, streamed as `POST /conversation_messages` streams one; its `start` names in `replaces` the version it replaces.', new \ArrayObject(['text/event-stream' => ['schema' => ['type' => 'string']]])),
            '409' => new OpenApiResponse('`chat.message_in_progress`: an answer is being written in this conversation; `message` names it. `chat.not_regenerable`: the message is an answer, not a question.'),
            '422' => new OpenApiResponse('A validation problem.'),
            '429' => new OpenApiResponse('`chat.personal_budget_exhausted` or `chat.budget_exhausted`: your monthly chat budget, or everyone\'s, is spent.'),
        ],
        summary: 'Answer one of your questions again, or edit it',
        description: self::REGENERATE_DESCRIPTION,
    ),
    status: 200,
    outputFormats: ['sse' => ['text/event-stream']],
    security: ChatAccess::GRANTED,
    denormalizationContext: ['groups' => [self::CREATE], 'allow_extra_attributes' => false],
    input: RegenerateInput::class,
    read: true,
    processor: RegenerateProcessor::class,
    name: 'mibtech_foundry_conversation_message_regenerate',
)]
#[Post(
    uriTemplate: '/conversation_messages/{id}/select',
    status: 200,
    description: 'Show a version of one of your messages: the conversation then follows it down to its newest reply (a message already shown changes nothing), and is returned as shown. The versions no longer shown stay. 409 `chat.message_in_progress` while an answer is being written.',
    security: ChatAccess::GRANTED,
    normalizationContext: ['groups' => [Conversation::READ, 'conversation:get', self::READ], 'skip_null_values' => false, AbstractObjectNormalizer::PRESERVE_EMPTY_OBJECTS => true],
    input: false,
    output: Conversation::class,
    read: true,
    processor: SelectMessageProcessor::class,
    name: 'mibtech_foundry_conversation_message_select',
)]
#[Post(
    uriTemplate: '/conversation_messages/{id}/apply',
    status: 200,
    description: self::APPLY_DESCRIPTION,
    openapi: new OpenApiOperation(
        responses: [
            '200' => new OpenApiResponse('The `propose` part, applied: `state` is `output-available` and `output.applied` the record read back.'),
            '403' => new OpenApiResponse('`proposal.denied`: your rights no longer allow it. `proposal.not_offered`: the chat no longer offers this write.'),
            '404' => new OpenApiResponse('`proposal.unknown_proposal`: the message holds no such proposal. `proposal.not_found`: the record is gone.'),
            '409' => new OpenApiResponse('`proposal.already_applied`, `proposal.already_failed`, `proposal.being_applied`, `proposal.stale` (the record changed since the preview), `proposal.conflict`, `proposal.answer_in_progress`.'),
            '410' => new OpenApiResponse('`proposal.expired`.'),
            '422' => new OpenApiResponse('`proposal.validation` or `proposal.refused_by_resource`, in the resource\'s own words.'),
            '503' => new OpenApiResponse('`proposal.writes_disabled`: the chat\'s writes are switched off.'),
        ],
        summary: 'Apply a change one of your answers proposed',
        description: self::APPLY_DESCRIPTION,
    ),
    security: ChatAccess::GRANTED,
    denormalizationContext: ['groups' => [ApplyProposalInput::GROUP], 'allow_extra_attributes' => false],
    input: ApplyProposalInput::class,
    read: true,
    processor: ApplyProposalProcessor::class,
    name: 'mibtech_foundry_conversation_message_apply',
)]
class ConversationMessage
{
    public const string READ = 'conversation_message:read';

    public const string CREATE = 'conversation_message:create';

    private const string SEND_DESCRIPTION = 'Send a message; the answer is written in the background and streams back on the same response as server-sent events in the Vercel AI SDK UI message stream protocol, version 1. A transient `data-status` part `{queued: true}` says the answer waits for a free worker, `{queued: false}` that it started. A closed connection leaves the answer running: follow it again at `GET /conversations/{id}/stream`. Tools declared in `clientTools` are the client\'s: a call to one streams as `tool-input-available` (`dynamic: true`) and the answer ends `awaiting_client`; send their `toolOutputs` instead of text and the same answer resumes.';

    private const string APPLY_DESCRIPTION = 'Apply a change one of your answers proposed (a `propose` part awaiting approval, named by its `approval.id`): once, as you, with your rights at this moment, only while the record is as previewed and before `approval.descriptor.expiresAt`. Answers the part with what became of it; a refusal is a problem whose `reason` is `proposal.<code>`, with the part as it now stands in `proposal`.';

    private const string REGENERATE_DESCRIPTION = 'Answer one of your questions again, or edit it with `text`: a new version of the question, or of its answer, is written and shown, and the earlier versions stay.';

    public const string TOOL_AWAITING = 'input-available';

    public const string TOOL_DONE = 'output-available';

    public const string TOOL_FAILED = 'output-error';

    public const string TOOL_APPROVAL_REQUESTED = 'approval-requested';

    public const string TOOL_APPROVAL_RESPONDED = 'approval-responded';

    public const string TOOL_DENIED = 'output-denied';

    public const string PART_DONE = 'done';

    private const array TOOL_VALUES = ['input', 'output'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups([self::READ])]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'messages')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Conversation $conversation;

    #[ORM\Column(enumType: ConversationMessageRole::class)]
    #[Groups([self::READ])]
    private ConversationMessageRole $role;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?self $parent = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?self $replaces = null;

    /** @var list<array<string, mixed>> */
    #[ORM\Column(type: Types::JSON)]
    #[Groups([self::READ])]
    #[ApiProperty(
        description: 'The message as an AI SDK UIMessage\'s parts. Each tool call of an answer is a `dynamic-tool` part, with `providerExecuted` for a call of a server tool; a proposed change is the `propose` call awaiting approval, shown with what became of it, read now. A file the person attached, or the model created, is a `file` part; a passage of an attached document the answer cites is a `source-document` part.',
        schema: [
            'type' => 'array',
            'items' => [
                'type' => 'object',
                'properties' => [
                    'type' => ['type' => 'string', 'enum' => [ConversationMessagePartType::Text->value, ConversationMessagePartType::Reasoning->value, ConversationMessagePartType::DynamicTool->value, ConversationMessagePartType::StepStart->value, ConversationMessagePartType::SourceUrl->value, ConversationMessagePartType::SourceDocument->value, ConversationMessagePartType::File->value]],
                    'id' => ['type' => 'string'],
                    'text' => ['type' => 'string', 'description' => 'A text, or a reasoning: a summary of what the model thought.'],
                    'sourceId' => ['type' => 'string'],
                    'url' => ['type' => 'string', 'description' => 'A `source-url`: the page a web search or a web fetch read. A `file`: where to download it, as the person whose conversation it is.'],
                    'title' => ['type' => 'string'],
                    'mediaType' => ['type' => 'string', 'description' => 'A `file` or a `source-document`: its type, read from its content.'],
                    'filename' => ['type' => 'string'],
                    'providerMetadata' => ['type' => 'object', 'description' => 'A `source-document`: `anthropic` holds the citation as the model wrote it: `cited_text`, and its pages or characters.'],
                    'toolCallId' => ['type' => 'string'],
                    'toolName' => ['type' => 'string'],
                    'state' => ['type' => 'string', 'enum' => [self::PART_DONE, self::TOOL_AWAITING, self::TOOL_APPROVAL_REQUESTED, self::TOOL_APPROVAL_RESPONDED, self::TOOL_DONE, self::TOOL_FAILED, self::TOOL_DENIED]],
                    'input' => ['type' => 'object'],
                    'output' => new \ArrayObject(['description' => 'A read: its `resource` and `url`, the API call it made. A proposed change applied: `{applied: the record read back}`.']),
                    'errorText' => ['type' => 'string'],
                    'providerExecuted' => ['type' => 'boolean', 'description' => 'A `dynamic-tool` part of one of Anthropic\'s server tools (`code_execution`, `web_search`, `web_fetch`): it ran at Anthropic, and the client sends no output for it.'],
                    'approval' => [
                        'type' => 'object',
                        'description' => 'A proposed change: `id` names it at apply; `descriptor` is the change as previewed.',
                        'properties' => [
                            'id' => ['type' => 'string'],
                            'approved' => ['type' => 'boolean'],
                            'reason' => ['type' => 'string'],
                            'descriptor' => [
                                'type' => 'object',
                                'properties' => [
                                    'operation' => ['type' => 'string'],
                                    'kind' => ['type' => 'string', 'enum' => [WriteOperation::CREATE, WriteOperation::UPDATE, WriteOperation::DELETE, WriteOperation::ACTION]],
                                    'target' => ['type' => ['string', 'null']],
                                    'preview' => ['type' => 'object', 'properties' => ['before' => ['type' => ['object', 'null']], 'after' => ['type' => ['object', 'null']], 'effect' => ['type' => ['string', 'null']]]],
                                    'expiresAt' => ['type' => 'string', 'format' => 'date-time'],
                                ],
                            ],
                        ],
                        'required' => ['id'],
                    ],
                ],
                'required' => ['type'],
            ],
        ],
    )]
    private array $parts = [];

    /** @var list<array<string, mixed>>|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $turnRecord = null;

    #[ORM\Column(nullable: true, enumType: ConversationMessageStatus::class)]
    #[Groups([self::READ])]
    private ?ConversationMessageStatus $status = null;

    #[ORM\Column(length: 64, nullable: true)]
    #[Groups([self::READ])]
    #[ApiProperty(description: 'Why the answer failed: the `errorCode` of the stream\'s `finish`; null unless `status` is `failed`.')]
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
    #[Groups([self::READ])]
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
     * @param list<array<string, mixed>>                               $fileParts
     */
    public static function fromPerson(Conversation $conversation, string $text, ?string $clientReference, array $context, \DateTimeImmutable $now, array $fileParts = []): self
    {
        $message = new self($conversation, ConversationMessageRole::User, $now);
        $message->parts = [...$fileParts, ['type' => ConversationMessagePartType::Text->value, 'text' => $text]];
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

    #[Groups([self::READ])]
    #[ApiProperty(description: 'The message this one follows: an answer follows its question, a question the answer it replies to; null for a first question.', readableLink: false)]
    public function getParent(): ?self
    {
        return $this->parent;
    }

    /** @return list<self> */
    #[Groups([self::READ])]
    #[ApiProperty(description: 'The versions of this message, oldest first, itself included: the questions edited from one another, or the answers retried for one question. Select one to show it.', readableLink: false)]
    public function getVersions(): array
    {
        return $this->conversation->childrenOf($this->parent);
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

    /** @return list<array<string, mixed>> */
    public function getFileParts(): array
    {
        return array_values(array_filter($this->parts, static fn (array $part): bool => ConversationMessagePartType::File->value === $part['type']));
    }

    public function getText(): string
    {
        return implode('', array_column(array_filter($this->parts, static fn (array $part): bool => ConversationMessagePartType::Text->value === $part['type']), 'text'));
    }

    /** @return list<array<string, mixed>>|null */
    public function getTurnRecord(): ?array
    {
        return $this->turnRecord;
    }

    /** @return array<string, mixed>|null */
    public function proposalPart(string $reference): ?array
    {
        foreach ($this->getParts() as $part) {
            if ($reference === ($part['approval']['id'] ?? null)) {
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
     * @param list<array<string, mixed>> $parts
     * @param list<array<string, mixed>> $turnRecord
     */
    public function finish(ConversationMessageStatus $status, ?string $errorCode, array $parts, array $turnRecord, TokenSpend $usage): void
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
    }

    public function awaitsClient(): bool
    {
        return ConversationMessageStatus::AwaitingClient === $this->status;
    }

    /** @return list<array{toolCallId: string, toolName: string, input: array<string, mixed>}> the calls the client runs: a server tool's ran at Anthropic */
    public function pendingToolCalls(): array
    {
        return array_values(array_map(
            static fn (array $part): array => ['toolCallId' => (string) $part['toolCallId'], 'toolName' => (string) $part['toolName'], 'input' => (array) $part['input']],
            array_filter(array_map(static fn (array $part): array => self::readPart($part, objects: false), $this->parts), static fn (array $part): bool => self::isPendingToolCall($part) && true !== ($part['providerExecuted'] ?? null)),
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
        return array_replace($part, null === $errorText ? ['state' => self::TOOL_DONE, 'output' => $output] : ['state' => self::TOOL_FAILED, 'errorText' => $errorText]);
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
     * @param list<array<string, mixed>> $parts what its lost run had streamed, as sent
     */
    public function lose(string $errorCode, array $parts, string $notRun, \DateTimeImmutable $now): void
    {
        if (null === $this->status) {
            $this->stopRequestedAt ??= $now;
            $this->status = ConversationMessageStatus::Failed;
            $this->errorCode = $errorCode;
            $this->parts = array_map(self::storedPart(...), self::withPendingCallsNotRun($parts, $notRun));
        }
    }

    public function charge(TokenSpend $usage): void
    {
        $this->usage = $this->usage->addCost($usage);
    }

    /** @return array{model: ?string, input: int, output: int, cached: int}|null */
    #[Groups([self::READ])]
    public function getTokenUsage(): ?array
    {
        return $this->usage->toArray();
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
    #[Groups([self::READ])]
    #[ApiProperty(
        description: 'What the person was looking at when they sent this message, as the client sent it: the API call behind the page. Null when none was sent, and on answers.',
        schema: ['type' => ['object', 'null'], 'properties' => ['query' => ['type' => 'string']], 'required' => ['query']],
    )]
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
    public static function isPendingToolCall(array $part): bool
    {
        return ConversationMessagePartType::DynamicTool->value === $part['type'] && self::TOOL_AWAITING === $part['state'];
    }
}
