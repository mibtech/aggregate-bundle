<?php

namespace Mibtech\FoundryBundle\Chat\Enum;

enum ConversationMessagePartType: string
{
    case Text = 'text';
    case DynamicTool = 'dynamic-tool';
    case StepStart = 'step-start';
    case Proposal = 'data-proposal';
}
