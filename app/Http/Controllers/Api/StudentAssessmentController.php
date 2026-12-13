<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AssessmentScore;
use App\Models\UnitRegistration;
use Illuminate\Http\Request;

class StudentAssessmentController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        if (! $user->hasRole('student') || ! $user->hasPermission('assessments.view_own')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        $student = $user->studentProfile;
        if (! $student) {
            return response()->json([
                'success' => true,
                'has_profile' => false,
                'data' => [],
            ]);
        }

        $regs = UnitRegistration::with(['items:id,unit_registration_id,unit_id,status'])
            ->where('student_profile_id', $student->id)
            ->get();
        $activePairs = [];
        $droppedPairs = [];
        foreach ($regs as $reg) {
            foreach ($reg->items as $it) {
                $k = ((int) $reg->semester_id).':'.((int) $it->unit_id);
                if (strtolower((string) $it->status) === 'dropped') {
                    $droppedPairs[$k] = true;
                } elseif ($reg->status !== 'rejected') {
                    $activePairs[$k] = true;
                }
            }
        }

        $scores = AssessmentScore::with(['assessment.assessmentType', 'assessment.teacherAssignment.unit'])
            ->where('student_profile_id', $student->id)
            ->whereHas('assessment', function ($q) {
                $q->whereIn('status', ['published', 'locked']);
            })
            ->get()
            ->filter(function (AssessmentScore $sc) use ($activePairs, $droppedPairs) {
                $ta = $sc->assessment?->teacherAssignment;
                if (! $ta) {
                    return false;
                }
                $k = ((int) $ta->semester_id).':'.((int) $ta->unit_id);

                return ! (isset($droppedPairs[$k]) && ! isset($activePairs[$k]));
            })
            ->values();

        return response()->json([
            'success' => true,
            'has_profile' => true,
            'data' => $scores,
        ]);
    }
}
