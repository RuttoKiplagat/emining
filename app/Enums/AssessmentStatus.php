<?php

namespace App\Enums;

enum AssessmentStatus: string
{
    case DRAFT = 'draft';
    case PUBLISHED = 'published';
    case LOCKED = 'locked';
}
