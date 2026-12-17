<?php

namespace Mibtech\FoundryBundle\Chat\Write;

enum WriteProposalStatus: string
{
    case Pending = 'pending';
    case Applying = 'applying';
    case Applied = 'applied';
    case Failed = 'failed';
}
