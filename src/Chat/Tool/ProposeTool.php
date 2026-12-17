<?php

namespace Mibtech\FoundryBundle\Chat\Tool;

use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Write\ChatProposals;
use Mibtech\FoundryBundle\Chat\Write\WriteCatalog;
use Mibtech\FoundryBundle\Chat\Write\WriteOperation;
use Mibtech\FoundryBundle\Chat\Write\WriteProposalStore;
use Mibtech\FoundryBundle\Chat\Write\WriteRefusal;
use Mibtech\FoundryBundle\Chat\Write\WriteRouteResolver;
use Symfony\Component\HttpFoundation\Response;

/**
 * A proposal is the write run as a dry run through its own route, kept server-side for minutes and
 * bound to its conversation; nothing moves until the person applies it.
 */
final readonly class ProposeTool implements ToolInterface
{
    public const string NEXT = 'Show the person what changes. They apply it with the Apply button on its card; you cannot apply it.';

    private const string ASK_FIRST = ' Show the person what references it and ask before changing or removing any of it.';

    public function __construct(
        private WriteCatalog $catalog,
        private WriteRouteResolver $routes,
        private WriteProposalStore $store,
        private SubRequestReader $reader,
        private ToolError $error,
    ) {
    }

    public function name(): string
    {
        return 'propose';
    }

    public function description(): string
    {
        return <<<'TXT'
            Prepare a change the person may make, without making it. Name the resource and the
            operation as list_resources lists them under writes, the target's @id for an update, a
            delete or an action, and the fields in payload. Answers a preview of the record before
            and after; nothing changes until the person applies it with the Apply button on its
            card, which you cannot do. Every value comes from the person or from a record you read:
            when the operation needs one they did not give, ask them for it. A refusal is final:
            correct the payload and propose again. When a delete is refused because the record is
            still referenced, show the person what references it and ask before changing or
            removing any of it.
            TXT;
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'resource' => ['type' => 'string', 'description' => 'A resource you may change, as list_resources names it.'],
                'operation' => ['type' => 'string', 'description' => 'create, update, delete, or an action name, as list_resources lists it under writes.'],
                'target' => ['type' => 'string', 'description' => 'The @id of the record to change, for an update, a delete or an action. Leave out for create.'],
                'payload' => ['type' => 'object', 'description' => 'The fields to write, as list_resources names them for the operation, each in its kind: a relation is an @id, a boolean is true or false, a list is an array. Path fields go here too.'],
            ],
            'required' => ['resource', 'operation'],
            'additionalProperties' => false,
        ];
    }

    public function call(array $arguments, Conversation $conversation): ToolResult
    {
        $resource = \is_string($arguments['resource'] ?? null) ? $arguments['resource'] : '';
        $operation = \is_string($arguments['operation'] ?? null) ? $arguments['operation'] : '';
        $target = \is_string($arguments['target'] ?? null) ? $arguments['target'] : null;
        $payload = \is_array($arguments['payload'] ?? null) ? $arguments['payload'] : [];

        if (!\in_array($resource, $this->catalog->resourceNames(), true)) {
            return $this->error->unknownResource($resource, $this->catalog->resourceNames());
        }
        $write = $this->catalog->get($resource.'.'.$operation);
        if (null === $write || !$this->catalog->mayPropose($write)) {
            return $this->error->unknownOperation($resource, $operation, $this->proposableOn($resource));
        }
        $reason = $this->catalog->exclusionOf($write);
        if (null !== $reason) {
            return $this->error->operationNotOffered($write->name, $reason);
        }
        $refusal = $this->refusePayload($write, $payload);
        if (null !== $refusal) {
            return $refusal;
        }

        $route = $this->routes->resolve($write, $target, $payload);
        if (\is_string($route)) {
            return $this->error->invalidValue($route);
        }

        $before = null;
        if (null !== $route->target) {
            $read = $this->reader->get($route->target);
            if ($read->getStatusCode() >= 400) {
                return $this->error->notFound();
            }
            $before = $this->reader->body($read);
        }

        $dryRun = $this->reader->write($route->method, $route->path, $route->body, dryRun: true);
        if ($dryRun->getStatusCode() >= 400) {
            return $this->refused(WriteRefusal::of($dryRun, $this->reader));
        }

        $proposal = $this->store->create((int) $conversation->getId(), $write->name, $route->target, $payload, null === $before ? null : self::fingerprint($before));
        $preview = $this->preview($write, $before, $dryRun);

        return ToolResult::proposed([
            'proposal' => $proposal->reference,
            'expiresIn' => $this->store->ttl(),
            'operation' => $write->name,
            'target' => $route->target,
            'preview' => $preview,
            'next' => self::NEXT,
        ], ChatProposals::approval($proposal, $write, $preview));
    }

    /**
     * The record as it was previewed, without what the API generates anew on each read: a proposal
     * applies only to the record the person saw.
     *
     * @param array<string, mixed> $record
     */
    public static function fingerprint(array $record): string
    {
        unset($record['@context']);

        return hash('sha256', json_encode(LeanRows::of($record), \JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $payload */
    private function refusePayload(WriteOperation $write, array $payload): ?ToolResult
    {
        $fields = array_column($this->catalog->fieldsOf($write), null, 'name');
        $writable = [...array_keys($fields), ...$write->pathFields];
        foreach ($payload as $field => $value) {
            $field = (string) $field;
            if (!\in_array($field, $writable, true)) {
                return $this->error->notWritableField($write->name, $field, $writable);
            }
            if (!self::fitsRelation($fields[$field]['type'] ?? null, $value)) {
                return $this->error->notAnIri($field);
            }
        }

        return null;
    }

    /** A relation is written by its @id alone: an embedded record would be created or changed through it, out of the person's sight. */
    private static function fitsRelation(?string $type, mixed $value): bool
    {
        return match ($type) {
            'relation' => null === $value || \is_string($value),
            'relations' => \is_array($value) && array_is_list($value) && [] === array_filter($value, static fn (mixed $item): bool => !\is_string($item)),
            default => true,
        };
    }

    private function refused(WriteRefusal $refusal): ToolResult
    {
        return match ($refusal->reason) {
            WriteRefusal::VALIDATION => $this->error->validation((string) $refusal->detail),
            WriteRefusal::DENIED => $this->error->denied(),
            WriteRefusal::NOT_FOUND => $this->error->notFound(),
            WriteRefusal::CONFLICT => $this->error->refused($refusal->detail.self::ASK_FIRST),
            WriteRefusal::REFUSED => $this->error->refused((string) $refusal->detail),
            default => $this->error->internal(),
        };
    }

    /**
     * @param array<string, mixed>|null $before
     *
     * @return array{before: array<string, mixed>|null, after: array<string, mixed>|null, effect?: string|null}
     */
    private function preview(WriteOperation $write, ?array $before, Response $dryRun): array
    {
        $before = null === $before ? null : LeanRows::of($before);
        if (WriteOperation::DELETE === $write->kind) {
            return ['before' => $before, 'after' => null];
        }
        if (WriteOperation::ACTION === $write->kind) {
            return ['before' => $before, 'after' => null, 'effect' => $write->purpose()];
        }
        $after = '' === (string) $dryRun->getContent() ? null : LeanRows::of($this->reader->body($dryRun));
        if (WriteOperation::CREATE === $write->kind && null !== $after) {
            $after = ['@id' => null] + $after;
        }

        return ['before' => $before, 'after' => $after];
    }

    /** @return list<string> */
    private function proposableOn(string $resource): array
    {
        $names = [];
        foreach ($this->catalog->forResource($resource) as $write) {
            if ($this->catalog->mayPropose($write) && null === $this->catalog->exclusionOf($write)) {
                $names[] = $write->operation;
            }
        }

        return $names;
    }
}
