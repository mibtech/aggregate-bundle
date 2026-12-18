# foundry-bundle

Foundry's Symfony bundle for API Platform resources:

- query filters with operators, validated values and documented OpenAPI forms;
- aggregate endpoints: `GET /{resource}/aggregate` groups the rows the collection serves and returns counts, sums, averages, minimums, maximums and distinct counts per group, with totals;
- sensitive fields: hidden or pseudonymised for any caller but a person signed in to the API;
- an in-app AI chat: conversations streamed in the Vercel AI SDK UI message stream, answered by a Messenger worker that reads the API as the person.

Requires PHP 8.5, Symfony 8.1, API Platform 5 with Doctrine ORM 3, and PostgreSQL (the queries use `date_trunc` and window functions).

## Install

```bash
composer require mibtech/foundry-bundle
```

Flex has no recipe for it: add the bundle to `config/bundles.php` if it is not there.

```php
Mibtech\FoundryBundle\MibtechFoundryBundle::class => ['all' => true],
```

The bundle registers its services, translations and DQL functions (`DATE_TRUNC`, `COUNT_OVER`, `SUM_OVER`, `MIN_OVER`, `MAX_OVER`) itself. The functions reach a single default entity manager only; with several, register them on each in your Doctrine config.

## Filters

Declare them as API Platform query parameters:

```php
#[GetCollection(parameters: [
    'id' => new QueryParameter(filter: SelfIriFilter::class),
    'title' => new QueryParameter(filter: new TextFilter()),
    'status' => new QueryParameter(filter: new EnumFilter(ArticleStatus::class)),
    'publishedAt' => new QueryParameter(filter: new DateFilter()),
    'author.name' => new QueryParameter(filter: new TextFilter()),
])]
```

| Filter | Accepts |
|---|---|
| `TextFilter` | `title=x`, `title[]=x`, and `[ne]`, `[contains]`, `[start]`, `[end]`, `[word]` |
| `EnumFilter` | a case, a list of cases, `[ne]`; any other value is refused |
| `DateFilter` | `[gt]`, `[gte]`, `[lt]`, `[lte]`, `[ne]` with a date or an ATOM date-time; a bare value or a range is refused |
| `IriTreeFilter` | like `IriFilter`, on a direct relation or a path, one IRI or several, and also the records below each one in its tree; see below |
| `SelfIriFilter` | the resource's own IRI, a list, `[ne]`; an IRI of another resource answers 400 with `filter.other_resource_iri`, translated in the `errors` domain |

`IriTreeFilter` reads the tree from the related entity's relation to itself, `parent` by default (`new IriTreeFilter(parent: 'container')` to rename it), in one PostgreSQL `WITH RECURSIVE` query whatever the depth; a loop in the data ends the walk. An IRI of another resource, or of no record, matches nothing; an operator such as `[ne]` is refused with a 422. A path that is not a chain of owning to-one relations, or a tree without that parent relation, fails when the metadata is built.

```php
'model.category' => new QueryParameter(filter: new IriTreeFilter(), description: 'The category, as an IRI. The categories below it are included.'),
```

`SearchParameter` is a free-text search over the resource's fields, its related records' fields included:

```php
'q' => new SearchParameter(['name', 'location.name', 'assignedTo.displayName']),
```

It finds the records where one of the fields contains the text, and leaves out a field the user cannot read: a field whose `#[ApiProperty(security: ...)]` rule is false with no record, or needs one (`object`). A field on a relation or an embeddable (`location.name`, `address.city`) is searched only when each relation or embeddable property on its path, and the field itself, passes its `#[ApiProperty(security: ...)]` read rule; the related resource's operation `security` is not checked. A resource read through `stateOptions` is searched on its entity: a field must pass both the resource property's own read rule, when it has one, and the rules on the entity's path. Its search paths must start with the resource's own property names, which the entity's must match; a path that does not fails when the metadata is built. A path that is not a Doctrine relation, embeddable or field fails when the metadata is built. It answers 200, never 403. With every field left out, it finds nothing.

`QueryParameterDecorator` runs on every operation. It adds each filter's value constraints (`ValueConstrainedFilterInterface`), casts an `EnumFilter` value to its enum, documents `IriFilter` parameters as IRIs, describes `FreeTextQueryFilter` parameters, sets `property` on a dotted key, and declares the base key of `order[...]` so strict validation accepts a sort.

## Aggregates

Mark an entity that has a `GetCollection`:

```php
#[Aggregatable(groupBy: ['status', 'orderedAt', 'customer', 'customer.country'], measures: ['amount', 'quantity'])]
#[GetCollection(security: "is_granted('ROLE_USER')", parameters: ['status' => new QueryParameter(filter: new ExactFilter())])]
class Order
```

- `groupBy`: the fields a call may group by, including to-one paths. Left out (`null`), it is derived from the served string, boolean, enum and date fields and owning to-one relations. A path such as `customer.country` needs the list to declare the `customer:ref` group, and may read only the fields of that group.
- `measures`: the numeric fields that `sum`, `avg`, `min` and `max` accept.
- `dayWindow`: when set, grouping a date by day needs both date bounds, at most that many days apart.

The aggregate operation is cloned from the class's shortest collection without URI variables, so its security, filters, formats and Doctrine query extensions apply; sorting parameters are dropped. A field under `ApiProperty(security: ...)`, on the root or on any record of a path, is accepted only for a caller who may read it; an expression that needs `object` denies it. A declaration the rules refuse (a to-many path, a text or unique column, a composite identifier, a filter that crosses a to-many relation) fails when the metadata is built.

### Example

A call takes `groupBy[]`, `interval[<date>]=day|week|month|quarter|year`, `sum[]`, `avg[]`, `min[]`, `max[]`, `distinct[]`, `order[<key>|<field>.<function>]=asc|desc`, the collection's filters, and `page`/`itemsPerPage` (at most 100).

`GET /orders/aggregate?groupBy[]=customer&sum[]=amount`

```json
{
  "@type": "Collection",
  "totalItems": 2,
  "member": [
    {"@type": "Aggregate", "customer": {"@id": "/customers/1", "@type": "Customer", "name": "Acme"}, "count": 3, "amount": {"sum": "180.00"}},
    {"@type": "Aggregate", "customer": null, "count": 1, "amount": {"sum": "5.00"}}
  ],
  "totals": {"count": 4, "amount": {"sum": "185.00"}}
}
```

A relation key shows the related record in its `<snake_case short name>:ref` group (`customer:ref` here) when the list declares that group, and its IRI alone otherwise. The record is read through its own collection's Doctrine query extensions; one they leave out is shown as its IRI alone. Decimals are strings at the column's scale. An undeclared field answers 422 with a message from the `aggregate` translation domain. The OpenAPI document describes each aggregate response.

### Extension points

A service implementing one of the first two is tagged by autoconfiguration; the third marks a filter class.

| Interface | Use |
|---|---|
| `FieldPolicyInterface` | Fields never shown as a key or measure (such as personal data), classes never reached through a path, fields left out of a derived `groupBy`. |
| `GroupByExpanderInterface` | Adds the keys a declared key implies, such as the parents of a relation. |
| `RowPreservingFilterInterface` | Marks a filter that never multiplies rows, so it may cross a to-many relation. |

## Sensitive fields

Mark a property, or a parameterless `get`/`has`/`is` accessor:

```php
#[Sensitive(Treatment::Pseudonymize)]
public ?string $email = null;

#[Sensitive(Treatment::Hidden)]
public ?string $phone = null;
```

A person signed in to the API reads the real values. Any other caller gets the treatments: the chat, a request with no signed-in user, and any serialization outside an API Platform request. `Hidden` removes the field; `Pseudonymize` replaces a scalar with a stable `psu_` stand-in. The treatments apply to nested records and to every item of a collection, after `ApiProperty(security: ...)`: a field it denies stays absent.

`PseudonymExactFilter` matches a pseudonymised field in the caller's terms: the real value for a person, the `psu_` value served in a row for any other caller. A real value from such a caller answers 422 with `filter.pseudonym_expected`, translated in the `errors` domain.

```php
'email' => new QueryParameter(filter: PseudonymExactFilter::class),
```

A sensitive field is never an aggregate key or measure, whoever calls: a group key is served raw, outside the record the treatments apply to. A relation to a record that carries one is left out of a derived `groupBy`; declare it to group by it, and its record is shown with the treatments.

Pseudonyms are an HMAC of the value under a secret, read from `FOUNDRY_PSEUDONYM_KEY` by default (`openssl rand -hex 32`). Changing it changes every pseudonym. A missing key fails when a pseudonym is first needed.

## Chat

Off by default. Enable it with the entity of the people who chat:

```yaml
mibtech_foundry:
    chat:
        user_class: App\Entity\User
        # model: claude-opus-5-5      # a Claude 4.6 or later model: the chat asks for summarized adaptive thinking
        # title_model: ~              # the chat's model when null
        # effort: medium              # low, medium, high, xhigh or max, sent as output_config.effort
        # web_search: false           # see Web search and web fetch
        # web_fetch: false
        # web_max_uses: 5             # the most searches, and the most fetches, one call of the model may make
        # code_execution: true        # see Files and citations
        # access_expression: "is_granted('chat:use')"
        # system_prompt: ...
        # languages: { en: English, fr: French, ar: Arabic }  # the locales an answer may be written in
        # max_message_chars: 8000
        # max_output_tokens: 32000
        # context_threshold: 40000    # tokens; above it, a conversation is trimmed after an answer
        # verbatim_turns: 3           # the latest questions a trimming keeps as they are
        # summary_instruction: ...
        # retention_days: 180         # after its last message
        # purge_days: 30              # after its deletion
        # budget:
        #     per_person_month: 5000000
        #     per_month: 5000000
        #     cost_weights: { input: 1.0, cache_write: 1.25, cache_read: 0.1, output: 5.0, web_search: 2500.0 }
        # worker:
        #     transport: chat
        #     statement_timeout_ms: ~
        # tools:
        #     reading_bound: 1000
        #     proposal_ttl: 600       # seconds a proposed write waits for the person
        #     writes_enabled: true    # off: no write is proposed, no proposal is applied
```

The bundle maps its entities (`Conversation`, `ConversationMessage`, `ConversationMessageEvent`, `ConversationFile`), resolves their user relation to `user_class`, and declares the `write_proposal` table, which only DBAL writes; a proposal is erased with its conversation. It ships no migrations: generate them in your project with `bin/console doctrine:migrations:diff`. PostgreSQL only.

The chat calls Claude through Anthropic's PHP SDK (`anthropic-ai/sdk`), with the key in `ANTHROPIC_API_KEY`, read when the first answer is written. The SDK sends its requests through the PSR-18 client it finds: Symfony's HTTP client, which the bundle requires, unless the project has another. Composer may ask whether to allow the `php-http/discovery` plugin; the bundle does not need it.

The model is told who is asking: after `system_prompt`, the instructions name the person's record by its IRI and, when the user class has a readable `displayName`, by that name, treated as the chat's tools serve it: pseudonymised under `#[Sensitive(Treatment::Pseudonymize)]`, left out under `Hidden`. "Me", "my" and "mine" in a question then mean that record. The user class must be an API resource. The person comes after the configured prompt, so every conversation starts with the same text.

After an answer whose context is above `context_threshold`, the turns before the latest `verbatim_turns` questions are trimmed: their tool results are cleared when that frees enough, else they are summarized by the chat's model. When the summary call fails, their tool results are cleared instead, and the failure is logged as an error. The context measured includes the latest turns, which a trimming keeps: when they, the instructions and the tools are already above the threshold, nothing is trimmed and an info line says so; raise `context_threshold` or lower `verbatim_turns`.

The title and the summary are asked at effort `low`, so the model's thinking leaves room for the text; `title_model` must accept `output_config.effort` (Claude 4.6 and later).

#### Upgrading from Symfony AI

- Remove `platform` from `mibtech_foundry.chat`, and the `symfony/ai-*` packages if nothing else in the project requires them.
- `model` now defaults to `claude-opus-5-5`; `effort` defaults to `medium`, the level Claude Opus 5.5 takes when none is sent.
- An answer's `turn_record` is now kept in the Messages API's own shape. An answer kept before the upgrade is sent back to the model as its text, without its tool calls and results. An answer still awaiting a client tool's outputs at the upgrade cannot go on: sending the outputs ends it as failed, with `errorCode: chat.not_resumable`; the person asks again.
- The token usage embedded in `conversation_message` gains `usage_web_searches`: generate a migration with `bin/console doctrine:migrations:diff`.

#### Upgrading to files and citations

- The new `conversation_file` table holds the files of the conversations, and `conversation` gains `container_id` and `container_expires_at`: generate a migration with `bin/console doctrine:migrations:diff`.
- A message carries its files in its JSON body, base64: PHP's `post_max_size` (and any proxy's body limit) must allow about 70 MB to take five files of 10 MB, and `memory_limit` must be 256M or more, as the request holds the body, its decoded JSON and each file's bytes.
- Code execution is on by default; set `code_execution: false` to keep the chat as it was, without spreadsheets and without files created.

#### Files and citations

A person attaches files to a message in `files`, each as the AI SDK sends a file part: `{"filename": "report.pdf", "url": "data:application/pdf;base64,…"}`. The chat takes images (JPEG, PNG, GIF, WebP) and PDF, and, while `code_execution` is on, Excel (`.xlsx`, `.xls`) and CSV; at most 5 files of 10 MB each. The type is read from the content, never from the URL or the name, except that a text file named `.csv` is a CSV; any other file is refused with a 422. A file is stored in the bundle's `conversation_file` table, belongs to its conversation, and is erased with it.

The worker sends each file once to Anthropic's Files API, and the question then goes to the model with it: an image as an image block, a PDF as a document block with citations on, a spreadsheet into the code-execution container (`container_upload`). Later turns send the same blocks back. The question keeps a `file` part per file (`mediaType`, `filename`, `url`), before its text. Before a conversation is erased, its files are deleted from the Files API; when a deletion fails, it is logged as an error and the conversation waits for the next run.

With `code_execution` on, the request adds Anthropic's server tool `code_execution_20260521`. Each file the model's code creates is downloaded from the Files API, stored, and streamed as a `file` part, `{"type": "file", "url": "/conversation_files/…", "mediaType": "image/png", "filename": "chart.png"}`, kept in the answer. `filename` is outside the stream chunk's schema, which allows it; the AI SDK keeps the part's `url` and `mediaType`. A created file above 10 MB, or one the API does not mark downloadable, is not kept: an error is logged, and it is deleted from the Files API. The container is reused while it lives, within a turn (a paused turn goes on in it) and across turns; when the API refuses it as expired, the call runs again once without it, in a new container.

`GET /conversation_files/{id}` downloads a file, as the person whose conversation it is: another person's file, or one of a deleted conversation, is not found. The id is random. The response is always an attachment, in the type read from the content, with `X-Content-Type-Options: nosniff` and a sandboxing `Content-Security-Policy`, since a created file may hold HTML or a script.

An answer that cites an attached PDF streams each citation as a `source-document` part (`sourceId`, `mediaType`, `title` and `filename`, the file's name), after the text that cites it, with the citation as the model wrote it (`cited_text`, its pages) in `providerMetadata.anthropic`, as the AI SDK's own Anthropic provider sends one.

Code execution is billed by the time its container runs, and a request that holds a spreadsheet is billed that time even when the model runs no code. The API reports `server_tool_use.code_execution_requests`, but the PHP SDK (1.22) does not expose it: the budget does not count code execution. The `_20260209` web tools run code of their own to filter results, and Anthropic advises against declaring `code_execution` beside them, as two execution environments can confuse the model. The bundle declares both when both are on; that pairing has not been checked with a real call.

#### Web search and web fetch

Both are off by default: the model holds the person's data, and a page it reads could get it to send that data out. On, the request adds Anthropic's server tools `web_search_20260209` or `web_fetch_20260209`, which run on Anthropic's side. Each page a search finds streams as a `source-url` part (`sourceId`, `url`, `title`), as the AI SDK's own Anthropic provider sends them; a page web fetch read streams as a `source-url` part too. These values come from the web: a client escapes them, and checks a URL's scheme, before showing or linking them.

Each call of the model may search, and fetch, at most `web_max_uses` times. Web fetch reads only an address the person wrote or a search found, never one from what the chat's own tools read (`url_sources.client_tool_results: none`): those results hold data other people wrote. Each search weighs `cost_weights.web_search` in the budget; the default is a search's price ($10 per 1,000) in Claude Opus 5.5 input tokens.

The `_20260209` versions filter results with code execution, so they are not eligible for zero data retention or HIPAA unless `allowed_callers: ["direct"]` is set, which the bundle does not set. Leave both off in a project that needs either.

| Service | Default | Replace it to |
|---|---|---|
| `ChatIdentityInterface` | `ChatIdentity`: a turn runs with the person's token, marked as the chat | identify the chat another way |
| `WritePolicyInterface` | `UserRightsWritePolicy`: the chat may propose whatever the person may do; the person applies each write | limit what the chat may propose |

Define your own service under the interface's name to replace the default.

`WriteExclusionProviderInterface` adds writes the chat never proposes, whoever asks. A service implementing it is tagged by autoconfiguration, and several add up. None is excluded by default.

```php
final class ChatExclusions implements WriteExclusionProviderInterface
{
    public function exclusions(): array
    {
        return ['api_keys.create' => 'the answer would carry a secret'];
    }
}
```

### Tools

`Toolbox` holds the tools the chat's model calls, run in process: `list_resources`, `get_item`, `query_collection`, `aggregate` (on the list's aggregate endpoint) and `propose` (see Writes). Each one reads the list's real route as an internal sub-request, so its security, field security, Doctrine extensions and filters apply as they do for the person. `Toolbox::call()` runs a tool only under a chat token (`ChatIdentityInterface::actAsChat()`), so the sensitive-field treatments apply to every result. A field the chat is not served as it is cannot filter or sort, and a sensitive field is never an aggregate key or measure, for any caller.

A result never holds more than `reading_bound` rows; above it, the result is cut and says so. A refusal or a failure is a result the model reads, with no internal detail.

The tools read through the `http_kernel` service, not the Kernel: in a Messenger worker, `Kernel::handle()` resets the services, the token included, from its second call. Call `actAsChat()` at the start of each message, as the worker resets the services after each one.

### Writes

The model never writes. `propose` runs the write through its real route as a dry run, as the person: the security, deserialization and validation run, and the operation's processor, the step that persists, dispatches or calls out, is skipped. Anything else the route wrote is rolled back, and the entity manager is cleared. A refusal (no right, an invalid value, a conflict) is the tool's result. An accepted dry run is stored as a proposal for `proposal_ttl` seconds, bound to the conversation and its owner, and streams as the `propose` call awaiting the person's approval.

`list_resources` with `resource` lists the writes the person may propose on it, named `<resource>.<operation>` (create, update, delete, or an action named by the path after the record), with the fields each takes, and those a project excluded, with the reason. A field marked `#[Sensitive]` is never offered and is refused in a payload: the chat would set a value the person never saw. A relation takes an @id only, never a record written through it.

The person applies it with `POST /conversation_messages/{id}/apply`. The write runs once, as the person with their rights at that moment, and only while the record is as previewed and the proposal has not expired. The chat never reaches that route.

### Routes

Each route is the access expression's and the owner's only: another person's conversation, or a deleted one, is not found. The chat itself never reaches them, so its tools neither list nor read them.

| Route | Does |
|---|---|
| `GET /conversations` | Your conversations, latest activity first. |
| `GET /conversations/{id}` | One of them, with the messages shown, in order. |
| `PATCH /conversations/{id}` | Renames it; a title you set is never replaced by a generated one. |
| `DELETE /conversations/{id}` | Leaves your list at once; erased `purge_days` later. |
| `GET /conversations/{id}/stream` | Follows the answer being written, from `Last-Event-ID` when sent; `204` when none is. |
| `POST /conversation_messages` | Sends a message (with `conversation: null`, starts a conversation), with its `files` if any, and streams its answer. With `toolOutputs` instead of text, resumes an answer that waits for the client. |
| `GET /conversation_messages/{id}` | One message. |
| `GET /conversation_files/{id}` | Downloads a file of one of your conversations, as a `file` part names it. |
| `POST /conversation_messages/{id}/stop` | Stops an answer being written; a queued one ends at once. |
| `POST /conversation_messages/{id}/regenerate` | Answers a question again, or a new version of it with `text`, which keeps the question's files. |
| `POST /conversation_messages/{id}/select` | Shows another version of a message. Pending proposals of the messages no longer shown expire. |
| `POST /conversation_messages/{id}/apply` | Applies a proposal of the message, `{"proposal": "prp_…"}` (its `approval.id`), and answers its part with the outcome. |

An answer streams as server-sent events in the Vercel AI SDK UI message stream, version 1 (`x-vercel-ai-ui-message-stream: v1`), and ends with `data: [DONE]`. Each event has an id, so a client that lost the connection follows again from where it stopped. A refusal is a problem document with a translated `detail` and a `reason`: `chat.message_in_progress` (409), `chat.not_regenerable` (409), `chat.no_pending_tool_call` (409), `chat.tool_outputs_mismatch` (422), and `chat.personal_budget_exhausted` or `chat.budget_exhausted` (429) once a monthly budget is spent.

The stream uses the standard chunks only, and a message's `parts` are the AI SDK `UIMessage` parts these chunks build: `step-start`, `text`, `reasoning`, `dynamic-tool`, `source-url`, `source-document` and `file`. A message read later is in the same shape.

Each tool call of an answer streams as `tool-input-start` and `tool-input-available` (`dynamic: true`, with `toolName` and `input`), then `tool-output-available` or `tool-output-error` (`errorText`, in the answer's language). A read's `output` is the API call it made, `{"resource": "contacts", "url": "/contacts/12"}`, for a client to open in its own screens; the output of any other of the bundle's own tools is null, so the rows they read are not sent to the client. A server tool's call is not held to that: code execution's `input` and `output` (the code, what it printed, a file it viewed) can carry the person's own rows, from an attached file or from what the chat's tools read. A client names each step from its `toolName`. A call still open when its answer ends gets a `tool-output-error` before the answer finishes, and is stored so.

A call of one of Anthropic's server tools (code execution, web search, web fetch) streams and is kept the same way, as the AI SDK's own Anthropic provider sends it, with `providerExecuted: true`: the run happened at Anthropic, and the client sends no output for it. A bash or text-editor call of code execution is named `code_execution`, its `input` the command with its `type` first (`{"type": "bash_code_execution", "command": "…"}`), its `output` the result as the API wrote it (`stdout`, `stderr`, `return_code`, and in `content` the ids of the files it created); a command that ran and failed is such an output, with its return code. In the parts, `stdout`, `stderr` and a viewed file's `content` keep their first 4 KB, with `truncated: true` when one was cut; the turn record keeps them whole, so the model reads all of it on later turns. A call cut at the output limit ends in `tool-output-error` at once, as it never gets its result, and a client never sends an output for a server tool's call. A web search's `input` is `{"query": "…"}` and its `output` the pages found (`url`, `title`, `pageAge`, `type`); a web fetch's `output` is the page read (`url`, `retrievedAt`, and its `content`: `type`, `title`, `citations`, `source` with its `type` and `mediaType`). Unlike the AI SDK's provider, the bundle leaves out a page's `encryptedContent` and a fetched page's text (`source.data`): no client uses them, they can be large, and the model gets them back from the turn record. A tool that could not run ends in `tool-output-error`, whose `errorText` is the tool's error as JSON, `{"type": "bash_code_execution_tool_result_error", "errorCode": "execution_time_exceeded"}`. A created file still streams as its `file` part, and each page as its `source-url` part, after the call's output. These outputs come from the model's code and from the web: a client escapes them before showing them. An answer stored before these parts existed has none, and reads as it did.

The model's reasoning streams as a `reasoning` part (`reasoning-start`, `reasoning-delta`, `reasoning-end`), kept in the answer. The chat asks for it as a summary (`thinking: {type: adaptive, display: summarized}`), so the model must take adaptive thinking (Claude 4.6 and later). Claude Opus 5.5 and Sonnet 5.5 think whatever is asked, so the summary costs nothing more; on a 4.6 model, the request turns thinking on and adds output tokens. Thinking blocks go back to the model unchanged, with their signatures. A trimming changes the history they were signed for, so the chat sends `prefix_mismatch_behavior: drop_block` (beta `thinking-binding-controls-2026-08-01`): the API then drops the blocks a trimming invalidated instead of refusing the request.

A proposal streams as the `propose` call followed by `tool-approval-request`, whose `approvalId` names the proposal and whose `approvalDescriptor` is the change as previewed:

```json
{"type": "tool-approval-request", "toolCallId": "toolu_01", "approvalId": "prp_8f3a0c2d19e4b7a6", "approvalDescriptor": {
  "operation": "tickets.update",
  "kind": "update",
  "target": "/tickets/12",
  "preview": {"before": {"@id": "/tickets/12", "title": "Old"}, "after": {"title": "New"}},
  "expiresAt": "2026-12-17T10:10:00+00:00"
}}
```

`kind` is `create`, `update`, `delete` or `action`; `target` is null for a create, and `preview.after` is null for a delete or an action, whose `preview.effect` is the operation's description. The preview is read as the chat, so sensitive fields are treated. The stored part is `approval-requested`, with `approval: {id, descriptor}`; a message read later shows it with what became of the proposal at that time:

| Proposal | Part |
|---|---|
| awaiting the person | `state: approval-requested` |
| being applied | `state: approval-responded`, `approval.approved: true` |
| applied | `state: output-available`, `output: {"applied": <the record read back>}`, `approval.approved: true` |
| refused at apply | `state: output-error`, `errorText` translated, `approval.approved: true` |
| expired | `state: output-denied`, `approval.approved: false`, `approval.reason` translated |

The person approves through `apply`, not through a `tool-approval-response`: the write runs on the server, as the person. `apply` answers the same part as it now stands, so a client replaces it by its `toolCallId`. A refusal is a problem document whose `reason` is `proposal.<code>`, with a translated `detail` and the part as it now stands in `proposal`: `unknown_proposal` (404, also for a proposal of another conversation), `answer_in_progress`, `already_applied`, `already_failed`, `being_applied`, `stale` (the record changed since the preview) or `conflict` (409), `expired` (410), `denied` or `not_offered` (403), `not_found` (404), `validation` or `refused_by_resource` (422, in the resource's own words), `writes_disabled` (503) and `unknown_outcome` (500). The next question tells the model what became of each proposal.

`clientTools` declares the tools the client runs on its own screen (name, description and JSON input schema). The model may call one: the call streams as `tool-input-available`, the answer ends `awaiting_client`, and the client sends the outputs back as `toolOutputs`.

### Worker

The answers are written by a Messenger worker. Define the transport that `worker.transport` names (Doctrine fits: the answer and its job are stored in one transaction), and run a worker container beside the API:

```yaml
framework:
    messenger:
        transports:
            chat:
                dsn: 'doctrine://default?queue_name=chat'
                retry_strategy: { max_retries: 2, delay: 1000 }
                options: { redeliver_timeout: 300 }
```

```yaml
# compose.yaml
services:
  chat-worker:
    image: ${IMAGES_PREFIX:-}app-php
    command: ['php', 'bin/console', 'messenger:consume', 'chat', 'scheduler_chat', '--time-limit=3600']
    restart: unless-stopped
    environment:
      ANTHROPIC_API_KEY: ${ANTHROPIC_API_KEY:?}
    depends_on:
      - database
```

The worker takes each answer once, runs the turn as its owner (`ChatIdentityInterface::actAsChat()`), and reads in the language of the person's request, carried in the message since a worker has no request. A redelivered answer that already started is skipped. Each answer beats while it runs; the `chat` schedule (`scheduler_chat`) declares an answer whose worker stopped beating lost every minute, and erases conversations past `retention_days` and `purge_days` once a day. Several workers can run side by side.

The model is called through `Claude`, which refuses a call once a budget is spent and caps its output to what is left. The SDK does not retry: the chat retries a call once, after a rate limit that asks to wait 10 seconds or less or an overload, and only while nothing of the answer has streamed. An answer cut at `max_output_tokens` goes on from where it stopped, up to three times. After an answer, the worker titles the conversation and, above `context_threshold`, clears old tool results or summarises its start.

## License

MIT
