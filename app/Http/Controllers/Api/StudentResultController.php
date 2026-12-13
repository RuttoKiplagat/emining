<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\StudentSemesterSummary;
use App\Models\StudentUnitResult;
use App\Services\ResultConsolidationService;
use Illuminate\Http\Request;

class StudentResultController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        if (! $user->hasRole('student') || ! $user->hasPermission('results.view_own')) {
            abort(403, 'Only authorized students can view their own results via this endpoint.');
        }

        $profile = $user->studentProfile;
        if (! $profile) {
            return response()->json([
                'has_profile' => false,
                'summaries' => [],
                'results' => [],
            ]);
        }

        $allStudentResults = StudentUnitResult::with(['unit:id,code,name,credit_hours', 'semester.academicYear:id,code,name'])
            ->where('student_profile_id', $profile->id)
            ->orderByDesc('semester_id')
            ->get();

        // Published results ONLY — unpublished rows are strictly filtered out and never serialized
        $results = $allStudentResults->where('is_published', true)->values();
        $unpublishedSemesterIds = $allStudentResults->where('is_published', false)
            ->pluck('semester_id')
            ->unique()
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $publishedSemesterIds = $results->pluck('semester_id')->unique()->values()->all();

        $summaries = empty($publishedSemesterIds)
            ? collect()
            : StudentSemesterSummary::with(['semester.academicYear:id,code,name'])
                ->where('student_profile_id', $profile->id)
                ->whereIn('semester_id', $publishedSemesterIds)
                ->orderByDesc('semester_id')
                ->get();

        $summaries = app(ResultConsolidationService::class)->maskSummariesForPublishedScope(
            $profile->id,
            $results,
            $summaries,
            $unpublishedSemesterIds
        );

        return response()->json([
            'has_profile' => true,
            'summaries' => $summaries,
            'results' => $results,
        ]);
    }
}
