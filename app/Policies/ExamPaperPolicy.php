<?php

namespace App\Policies;

use App\Models\ExamPaper;
use App\Models\User;

class ExamPaperPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('exams.view');
    }

    public function view(User $user, ExamPaper $examPaper): bool
    {
        return $user->hasPermission('exams.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('exams.manage_papers');
    }

    public function update(User $user, ExamPaper $examPaper): bool
    {
        return $user->hasPermission('exams.manage_papers');
    }
    
    public function score(User $user, ExamPaper $examPaper): bool
    {
        return $user->hasPermission('exams.enter_marks');
    }
}
