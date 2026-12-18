<?php

namespace Mibtech\FoundryBundle\Chat\Dto;

use ApiPlatform\Metadata\ApiProperty;
use Mibtech\FoundryBundle\Chat\ChatFiles;
use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Mibtech\FoundryBundle\Chat\Validator\ChatMessageLength;
use Mibtech\FoundryBundle\Chat\Validator\ClientTools;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

#[Assert\Expression('this.toolOutputs === [] or (this.text === null and this.files === [])', message: 'conversation_message.text_or_tool_outputs')]
final class ConversationMessageInput
{
    #[ApiProperty(description: 'One of your conversations, or null to start one. Required with toolOutputs.')]
    #[Groups([ConversationMessage::CREATE])]
    #[Assert\When(expression: 'this.toolOutputs !== []', constraints: [new Assert\NotNull(message: 'conversation_message.conversation.required')])]
    public ?Conversation $conversation = null;

    #[ApiProperty(description: 'A reference the client generates per message (the useChat message id fits); a resend with the same value is never run twice. Sent with text only.')]
    #[Groups([ConversationMessage::CREATE])]
    #[Assert\When(expression: 'this.toolOutputs === []', constraints: [new Assert\NotBlank(message: 'conversation_message.client_reference.required')])]
    #[Assert\Length(max: 100)]
    public ?string $clientReference = null;

    #[ApiProperty(description: 'The person\'s message. Not sent with toolOutputs.')]
    #[Groups([ConversationMessage::CREATE])]
    #[Assert\When(expression: 'this.toolOutputs === []', constraints: [new Assert\NotBlank(message: 'conversation_message.text.required', normalizer: 'trim')])]
    #[ChatMessageLength]
    public ?string $text = null;

    #[Groups([ConversationMessage::CREATE])]
    #[Assert\NotNull(message: 'conversation_message.context.required')]
    #[Assert\Valid]
    public ?ConversationMessageContext $context = null;

    /** @var list<ChatFileInput> */
    #[ApiProperty(description: 'Files the person attaches to the message, as the AI SDK\'s file parts: images (JPEG, PNG, GIF, WebP) and PDF, and Excel and CSV while code execution is on. At most 5, of 10 MB each. Sent with text only.')]
    #[Groups([ConversationMessage::CREATE])]
    #[Assert\Count(max: ChatFiles::MAX_FILES, maxMessage: 'conversation_message.files.too_many')]
    #[Assert\Valid]
    public array $files = [];

    /** @var list<ClientToolDeclaration> */
    #[ApiProperty(description: 'The tools this client runs on its own screen, sent with every message (WebMCP shape). The model may call them; the API never runs them.')]
    #[Groups([ConversationMessage::CREATE])]
    #[ClientTools]
    #[Assert\Valid]
    public array $clientTools = [];

    /** @var list<ClientToolOutput> */
    #[ApiProperty(description: 'The outputs of the client tool calls the latest answer awaits, one per call, instead of text: the answer resumes.')]
    #[Groups([ConversationMessage::CREATE])]
    #[Assert\Valid]
    public array $toolOutputs = [];
}
