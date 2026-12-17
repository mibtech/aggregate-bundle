<?php

namespace Mibtech\FoundryBundle\Chat;

enum ToolStep: string
{
    case Running = 'running';
    case Done = 'done';
    case Failed = 'failed';
}
