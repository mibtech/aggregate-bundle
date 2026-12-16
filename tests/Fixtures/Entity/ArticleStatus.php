<?php

namespace Mibtech\FoundryBundle\Tests\Fixtures\Entity;

enum ArticleStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Archived = 'archived';
}
