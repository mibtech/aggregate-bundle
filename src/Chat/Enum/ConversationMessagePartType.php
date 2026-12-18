<?php

namespace Mibtech\FoundryBundle\Chat\Enum;

enum ConversationMessagePartType: string
{
    case Text = 'text';
    case DynamicTool = 'dynamic-tool';
    case StepStart = 'step-start';
    case Reasoning = 'reasoning';
    case SourceUrl = 'source-url';
    case SourceDocument = 'source-document';
    case File = 'file';
}
