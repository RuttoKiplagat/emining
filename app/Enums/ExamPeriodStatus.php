<?php

namespace App\Enums;

enum ExamPeriodStatus: string
{
    case DRAFT = 'draft';
    case SCHEDULED = 'scheduled';
    case ACTIVE = 'active';
    case COMPLETED = 'completed';
    case LOCKED = 'locked';
}
