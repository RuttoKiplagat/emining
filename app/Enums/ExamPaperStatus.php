<?php

namespace App\Enums;

enum ExamPaperStatus: string
{
    case DRAFT = 'draft';
    case SCHEDULED = 'scheduled';
    case MARKS_ENTRY = 'marks_entry';
    case SUBMITTED = 'submitted';
    case APPROVED = 'approved';
    case LOCKED = 'locked';
}
