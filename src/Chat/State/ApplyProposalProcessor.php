<?php

namespace Mibtech\FoundryBundle\Chat\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Mibtech\FoundryBundle\Chat\ChatRefusal;
use Mibtech\FoundryBundle\Chat\Dto\ApplyProposalInput;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Mibtech\FoundryBundle\Chat\Extension\ChatIdentityInterface;
use Mibtech\FoundryBundle\Chat\Tool\LeanRows;
use Mibtech\FoundryBundle\Chat\Tool\ProposeTool;
use Mibtech\FoundryBundle\Chat\Tool\SubRequestReader;
use Mibtech\FoundryBundle\Chat\Write\ChatProposals;
use Mibtech\FoundryBundle\Chat\Write\WriteCatalog;
use Mibtech\FoundryBundle\Chat\Write\WriteOperation;
use Mibtech\FoundryBundle\Chat\Write\WriteProposal;
use Mibtech\FoundryBundle\Chat\Write\WriteProposalStatus;
use Mibtech\FoundryBundle\Chat\Write\WriteProposalStore;
use Mibtech\FoundryBundle\Chat\Write\WriteRefusal;
use Mibtech\FoundryBundle\Chat\Write\WriteRouteResolver;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @implements ProcessorInterface<ApplyProposalInput, Response>
 */
final readonly class ApplyProposalProcessor implements ProcessorInterface
{
    public const string UNKNOWN_PROPOSAL = 'unknown_proposal';
    public const string ANSWER_IN_PROGRESS = 'answer_in_progress';
    public const string WRITES_DISABLED = 'writes_disabled';
    public const string ALREADY_APPLIED = 'already_applied';
    public const string ALREADY_FAILED = 'already_failed';
    public const string BEING_APPLIED = 'being_applied';
    public const string EXPIRED = 'expired';
    public const string NOT_OFFERED = 'not_offered';
    public const string STALE = 'stale';
    public const string UNKNOWN_OUTCOME = 'unknown_outcome';

    private const array STATUS = [
        self::UNKNOWN_PROPOSAL => Response::HTTP_NOT_FOUND,
        self::ANSWER_IN_PROGRESS => Response::HTTP_CONFLICT,
        self::WRITES_DISABLED => Response::HTTP_SERVICE_UNAVAILABLE,
        self::ALREADY_APPLIED => Response::HTTP_CONFLICT,
        self::ALREADY_FAILED => Response::HTTP_CONFLICT,
        self::BEING_APPLIED => Response::HTTP_CONFLICT,
        self::EXPIRED => Response::HTTP_GONE,
        self::NOT_OFFERED => Response::HTTP_FORBIDDEN,
        self::STALE => Response::HTTP_CONFLICT,
        self::UNKNOWN_OUTCOME => Response::HTTP_INTERNAL_SERVER_ERROR,
        WriteRefusal::VALIDATION => Response::HTTP_UNPROCESSABLE_ENTITY,
        WriteRefusal::DENIED => Response::HTTP_FORBIDDEN,
        WriteRefusal::NOT_FOUND => Response::HTTP_NOT_FOUND,
        WriteRefusal::CONFLICT => Response::HTTP_CONFLICT,
        WriteRefusal::REFUSED => Response::HTTP_UNPROCESSABLE_ENTITY,
        WriteRefusal::FAILED => Response::HTTP_CONFLICT,
    ];

    /** The resource's own words, already in the person's language, say more than any generic message. */
    private const array WORDED_BY_RESOURCE = [WriteRefusal::VALIDATION, WriteRefusal::CONFLICT, WriteRefusal::REFUSED];

    public function __construct(
        private WriteProposalStore $store,
        private WriteCatalog $catalog,
        private WriteRouteResolver $routes,
        private SubRequestReader $reader,
        private ChatProposals $proposals,
        private ChatIdentityInterface $identity,
        private TokenStorageInterface $tokenStorage,
        private TranslatorInterface $translator,
        private ClockInterface $clock,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Response
    {
        $message = ReadData::of($context, ConversationMessage::class);
        $request = $context['request'] ?? null;
        $locale = $request instanceof Request ? $request->getLocale() : null;

        $part = $message->proposalPart((string) $data->proposal);
        if (null === $part) {
            return $this->refuse(null === $message->getStatus() ? self::ANSWER_IN_PROGRESS : self::UNKNOWN_PROPOSAL, null, null, $locale);
        }
        // The part names the proposal, and the proposal names its conversation: a part copied into
        // another conversation applies nothing.
        $proposal = $this->store->find((string) $part['approval']['id']);
        if (null === $proposal || $proposal->conversationId !== $message->getConversation()->getId()) {
            return $this->refuse(self::UNKNOWN_PROPOSAL, null, null, $locale);
        }

        $refusal = $this->refusalBeforeClaim($proposal);
        if (null === $refusal && !$this->store->claim($proposal)) {
            $refusal = WriteProposalStatus::Applied === $this->store->find($proposal->reference)?->status ? self::ALREADY_APPLIED : self::BEING_APPLIED;
        }
        if (null !== $refusal) {
            return $this->refuse($refusal, null, $this->proposals->live($part, $locale), $locale);
        }

        [$refusal, $detail] = $this->runAsThePerson($proposal);
        $shown = $this->proposals->live($part, $locale);

        return null === $refusal ? new JsonResponse($shown) : $this->refuse($refusal, $detail, $shown, $locale);
    }

    private function refusalBeforeClaim(WriteProposal $proposal): ?string
    {
        $expired = $proposal->isExpiredAt($this->clock->now());

        return match (true) {
            !$this->catalog->isEnabled() => self::WRITES_DISABLED,
            WriteProposalStatus::Applied === $proposal->status => self::ALREADY_APPLIED,
            WriteProposalStatus::Failed === $proposal->status => self::ALREADY_FAILED,
            WriteProposalStatus::Applying === $proposal->status => $expired ? self::UNKNOWN_OUTCOME : self::BEING_APPLIED,
            $expired => self::EXPIRED,
            default => null,
        };
    }

    /**
     * As the chat, so the record read back is treated as everything the chat shows; with the
     * person's rights as they stand now.
     *
     * @return array{?string, ?string} the refusal and the resource's own words for it, or none
     */
    private function runAsThePerson(WriteProposal $proposal): array
    {
        $previous = $this->tokenStorage->getToken();
        $user = $previous?->getUser();
        \assert($user instanceof UserInterface);
        $this->identity->actAsChat($user);
        $written = null;
        try {
            return $this->run($proposal, $written);
        } catch (\Throwable $e) {
            // A claimed proposal always ends with an outcome, or a retry would apply it twice.
            null === $written
                ? $this->store->conclude($proposal, WriteProposalStatus::Failed, ['reason' => self::UNKNOWN_OUTCOME])
                : $this->store->conclude($proposal, WriteProposalStatus::Applied, ['status' => $written, 'applied' => null]);

            throw $e;
        } finally {
            $this->tokenStorage->setToken($previous);
        }
    }

    /** @return array{?string, ?string} */
    private function run(WriteProposal $proposal, ?int &$written): array
    {
        $write = $this->catalog->get($proposal->operation);
        $route = null === $write || !$this->catalog->isAllowed($write) || null !== $this->catalog->exclusionOf($write)
            ? null
            : $this->routes->resolve($write, $proposal->target, $proposal->payload);
        if (null === $write || null === $route || \is_string($route)) {
            return $this->fail($proposal, self::NOT_OFFERED);
        }

        if (null !== $proposal->fingerprint) {
            $read = $this->reader->get((string) $proposal->target);
            if ($read->getStatusCode() >= 400 || ProposeTool::fingerprint($this->reader->body($read)) !== $proposal->fingerprint) {
                return $this->fail($proposal, self::STALE);
            }
        }

        $response = $this->reader->write($route->method, $route->path, $route->body);
        if ($response->getStatusCode() >= 500) {
            return $this->fail($proposal, self::UNKNOWN_OUTCOME);
        }
        if ($response->getStatusCode() >= 400) {
            $refusal = WriteRefusal::of($response, $this->reader);

            return $this->fail($proposal, $refusal->reason, $refusal->detail);
        }
        $written = $response->getStatusCode();

        $applied = WriteOperation::DELETE === $write->kind ? ['@id' => $route->target, 'deleted' => true] : $this->readBack($response, $route->target);
        $this->store->conclude($proposal, WriteProposalStatus::Applied, ['status' => $written, 'applied' => $applied]);

        return [null, null];
    }

    /** @return array{string, ?string} */
    private function fail(WriteProposal $proposal, string $reason, ?string $detail = null): array
    {
        $this->store->conclude($proposal, WriteProposalStatus::Failed, ['reason' => $reason]);

        return [$reason, $detail];
    }

    /** @return array<string, mixed> */
    private function readBack(Response $response, ?string $target): array
    {
        $written = $this->reader->body($response);
        $iri = \is_string($written['@id'] ?? null) ? $written['@id'] : $target;
        $read = null === $iri ? null : $this->reader->get($iri);

        return LeanRows::of(null !== $read && $read->getStatusCode() < 400 ? $this->reader->body($read) : $written);
    }

    /** @param array<string, mixed>|null $part */
    private function refuse(string $reason, ?string $detail, ?array $part, ?string $locale): Response
    {
        $detail = \in_array($reason, self::WORDED_BY_RESOURCE, true) && null !== $detail ? $detail : $this->translator->trans('proposal.'.$reason, [], 'chat', $locale);

        return ChatRefusal::response(self::STATUS[$reason] ?? Response::HTTP_CONFLICT, 'proposal.'.$reason, $detail, null === $part ? [] : ['proposal' => $part]);
    }
}
