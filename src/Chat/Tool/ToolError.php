<?php

namespace Mibtech\FoundryBundle\Chat\Tool;

use Symfony\Component\HttpFoundation\Response;

/** Each refusal says what the model can do instead, and never carries an internal detail. */
final readonly class ToolError
{
    /** @param list<string> $valid */
    public function unknownTool(string $tool, array $valid): ToolResult
    {
        return ToolResult::declined(\sprintf("Unknown tool '%s'. Tools: %s.", $tool, implode(', ', $valid)), 'unknown_tool');
    }

    /**
     * @param list<string> $unknown
     * @param list<string> $accepted
     */
    public function unknownArgument(string $tool, array $unknown, array $accepted): ToolResult
    {
        return ToolResult::declined(\sprintf(
            '%s takes no argument %s. Accepted arguments: %s.',
            $tool,
            implode(', ', array_map(static fn (string $name): string => "'".$name."'", $unknown)),
            implode(', ', $accepted),
        ), 'unknown_argument', ['tool' => $tool, 'arguments' => implode(',', $unknown)]);
    }

    /** @param list<string> $valid */
    public function unknownResource(string $resource, array $valid): ToolResult
    {
        $closest = self::closest($resource, $valid);

        return ToolResult::declined(\sprintf(
            "Unknown resource '%s'.%s Valid resources: %s.",
            $resource,
            [] === $closest ? '' : \sprintf(' Did you mean %s?', implode(' or ', $closest)),
            implode(', ', $valid),
        ), 'unknown_resource');
    }

    /** @param list<string> $aggregatable */
    public function notAggregatable(string $resource, array $aggregatable): ToolResult
    {
        return ToolResult::declined(\sprintf(
            "'%s' has no aggregate: read it with query_collection, or count with coverage.total when a filter expresses the question. Resources with an aggregate: %s.",
            $resource,
            implode(', ', $aggregatable),
        ), 'not_aggregatable', ['resource' => $resource]);
    }

    /** @param list<string> $declared */
    public function undeclaredParam(string $resource, string $param, array $declared): ToolResult
    {
        return ToolResult::declined(\sprintf(
            "Parameter '%s' is not declared on '%s'. Declared parameters: %s.",
            $param,
            $resource,
            implode(', ', $declared),
        ), 'undeclared_parameter');
    }

    public function outOfBoundaryIri(string $iri): ToolResult
    {
        return ToolResult::declined(\sprintf(
            "IRI '%s' is not a record you can fetch here. Follow @id links from query_collection results.",
            $iri,
        ), 'iri_out_of_boundary');
    }

    public function treatedField(string $resource, string $param, string $field, bool $pseudonymized): ToolResult
    {
        if ($pseudonymized) {
            return ToolResult::declined(\sprintf("'%s' on '%s' reads '%s', which is pseudonymized: only an exact match on one psu_ value, as served in a row, works. A search or a sort would give a wrong result. Use another field.", $param, $resource, $field), 'pseudonymized_filter');
        }

        return ToolResult::declined(\sprintf("'%s' on '%s' reads '%s', which is not served here, so it cannot filter or sort either. Use another field.", $param, $resource, $field), 'withheld_filter');
    }

    /** The resource's own refusal, which is written for a reader and says how to correct the call. */
    public function refused(string $detail): ToolResult
    {
        return ToolResult::declined($detail, 'refused_by_resource');
    }

    public function denied(): ToolResult
    {
        return ToolResult::declined('Permission denied: your roles do not grant access to this resource.', 'denied');
    }

    public function notFound(): ToolResult
    {
        return ToolResult::declined('Not found, or outside your access.', 'not_found');
    }

    public function invalidValue(string $detail): ToolResult
    {
        return ToolResult::declined(\sprintf('Invalid value: %s', $detail), 'invalid_value');
    }

    /** A refusal the resource did not explain, by its status alone. */
    public function forStatus(int $status): ToolResult
    {
        return match ($status) {
            Response::HTTP_FORBIDDEN, Response::HTTP_UNAUTHORIZED => $this->denied(),
            Response::HTTP_NOT_FOUND => $this->notFound(),
            Response::HTTP_BAD_REQUEST, Response::HTTP_UNPROCESSABLE_ENTITY => $this->invalidValue(\sprintf('the resource rejected the query (HTTP %d)', $status)),
            default => $this->internal(),
        };
    }

    /** @param list<string> $valid */
    public function unknownOperation(string $resource, string $operation, array $valid): ToolResult
    {
        return ToolResult::declined(\sprintf(
            "'%s' is not an operation of '%s' you may propose. Operations you may propose on %s: %s.",
            $operation,
            $resource,
            $resource,
            [] === $valid ? 'none' : implode(', ', $valid),
        ), 'unknown_operation', ['resource' => $resource]);
    }

    public function operationNotOffered(string $name, string $reason): ToolResult
    {
        return ToolResult::declined(\sprintf("'%s' is not offered in the chat: %s. The person makes this change in the application.", $name, $reason), 'operation_not_offered');
    }

    /** @param list<string> $fields */
    public function notWritableField(string $operation, string $field, array $fields): ToolResult
    {
        return ToolResult::declined(\sprintf("'%s' is not a field of '%s'. Fields: %s. Correct the payload and propose again.", $field, $operation, [] === $fields ? 'none' : implode(', ', $fields)), 'not_writable_field');
    }

    public function notAnIri(string $field): ToolResult
    {
        return $this->invalidValue(\sprintf("'%s' takes the @id of a record, as query_collection or get_item serves it, never a record to write through it.", $field));
    }

    public function validation(string $violations): ToolResult
    {
        return ToolResult::declined($violations."\nCorrect the payload and propose again.", 'validation');
    }

    public function internal(): ToolResult
    {
        return ToolResult::declined('The tool could not complete the request due to an internal error.', 'internal');
    }

    /**
     * @param list<string> $valid
     *
     * @return list<string>
     */
    private static function closest(string $name, array $valid): array
    {
        $near = [];
        foreach ($valid as $candidate) {
            if ('' !== $name && (str_contains($candidate, $name) || levenshtein($name, $candidate) <= 3)) {
                $near[] = $candidate;
            }
        }

        return \array_slice($near, 0, 5);
    }
}
