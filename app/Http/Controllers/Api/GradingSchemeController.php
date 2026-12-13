<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\GradingScheme;
use App\Models\Program;
use App\Services\ResultConsolidationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class GradingSchemeController extends Controller
{
    public function lookups(): JsonResponse
    {
        Gate::authorize('viewAny', GradingScheme::class);

        $programs = Program::query()
            ->where('is_active', true)
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'level']);

        return response()->json([
            'success' => true,
            'data' => [
                'programs' => $programs,
            ],
        ]);
    }

    public function index(): JsonResponse
    {
        Gate::authorize('viewAny', GradingScheme::class);

        $schemes = GradingScheme::query()
            ->with(['rules', 'program:id,code,name,level'])
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $schemes,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('create', GradingScheme::class);

        $validated = $this->validateSchemePayload($request);
        $this->assertValidRuleRanges($validated['rules']);

        $scheme = DB::transaction(function () use ($validated) {
            if ($validated['is_default'] ?? false) {
                GradingScheme::query()
                    ->when(
                        ! empty($validated['program_id']),
                        fn ($q) => $q->where('program_id', (int) $validated['program_id']),
                        fn ($q) => $q->whereNull('program_id')
                    )
                    ->where('is_default', true)
                    ->update(['is_default' => false]);
            }

            $scheme = GradingScheme::create([
                'name' => trim((string) $validated['name']),
                'program_id' => ! empty($validated['program_id']) ? (int) $validated['program_id'] : null,
                'is_default' => (bool) ($validated['is_default'] ?? false),
                'min_exam_pass_percentage' => $validated['min_exam_pass_percentage'] ?? 40.00,
                'rounding_decimals' => (int) ($validated['rounding_decimals'] ?? 2),
                'supplementary_max_grade' => array_key_exists('supplementary_max_grade', $validated)
                    ? ($validated['supplementary_max_grade'] !== null && trim((string) $validated['supplementary_max_grade']) !== '' ? strtoupper(trim((string) $validated['supplementary_max_grade'])) : null)
                    : 'C',
                'retake_max_grade' => ! empty($validated['retake_max_grade']) ? strtoupper(trim((string) $validated['retake_max_grade'])) : null,
                'description' => $validated['description'] ?? null,
                'is_active' => (bool) ($validated['is_active'] ?? true),
            ]);

            foreach ($validated['rules'] as $ruleData) {
                $scheme->rules()->create([
                    'min_score' => round((float) $ruleData['min_score'], 2),
                    'max_score' => round((float) $ruleData['max_score'], 2),
                    'grade' => strtoupper(trim((string) $ruleData['grade'])),
                    'grade_point' => round((float) $ruleData['grade_point'], 2),
                    'classification' => isset($ruleData['classification']) && trim((string) $ruleData['classification']) !== ''
                        ? trim((string) $ruleData['classification'])
                        : null,
                    'is_passing' => (bool) ($ruleData['is_passing'] ?? false),
                ]);
            }

            return $scheme->load(['rules', 'program:id,code,name,level']);
        });

        return response()->json([
            'success' => true,
            'message' => 'Grading scheme created successfully.',
            'data' => $scheme,
        ], 201);
    }

    public function update(Request $request, GradingScheme $gradingScheme): JsonResponse
    {
        Gate::authorize('update', $gradingScheme);

        $validated = $this->validateSchemePayload($request, $gradingScheme->id);
        $this->assertValidRuleRanges($validated['rules']);

        $updated = DB::transaction(function () use ($request, $gradingScheme, $validated) {
            $locked = GradingScheme::with('rules')->whereKey($gradingScheme->id)->lockForUpdate()->firstOrFail();

            // Prevent silently altering grading rules/thresholds on schemes referenced by published or frozen results.
            $referencedPublishedOrFrozen = \App\Models\StudentUnitResult::query()
                ->where('grading_scheme_id', $locked->id)
                ->where(function ($q) {
                    $q->where('is_published', true)
                        ->orWhereExists(function ($sq) {
                            $sq->select(\Illuminate\Support\Facades\DB::raw(1))
                                ->from('student_semester_summaries')
                                ->whereColumn('student_semester_summaries.student_profile_id', 'student_unit_results.student_profile_id')
                                ->whereColumn('student_semester_summaries.semester_id', 'student_unit_results.semester_id')
                                ->where('student_semester_summaries.is_frozen', true)
                                ->whereNull('student_semester_summaries.deleted_at');
                        });
                })
                ->exists();

            if ($referencedPublishedOrFrozen) {
                $existingSig = $locked->rules
                    ->sortBy('grade')
                    ->map(fn ($r) => [
                        strtoupper(trim((string) $r->grade)),
                        round((float) $r->min_score, 2),
                        round((float) $r->max_score, 2),
                        round((float) $r->grade_point, 2),
                        (bool) $r->is_passing,
                    ])
                    ->values()
                    ->all();
                $incomingSig = collect($validated['rules'])
                    ->map(fn ($r) => [
                        strtoupper(trim((string) $r['grade'])),
                        round((float) $r['min_score'], 2),
                        round((float) $r['max_score'], 2),
                        round((float) $r['grade_point'], 2),
                        (bool) ($r['is_passing'] ?? false),
                    ])
                    ->sortBy(fn ($item) => $item[0])
                    ->values()
                    ->all();

                $thresholdChanged = round((float) ($validated['min_exam_pass_percentage'] ?? 40.00), 2) !== round((float) $locked->min_exam_pass_percentage, 2)
                    || (int) ($validated['rounding_decimals'] ?? 2) !== (int) $locked->rounding_decimals;

                if ($existingSig !== $incomingSig || $thresholdChanged) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'rules' => 'Cannot modify grading rules or thresholds on a scheme already referenced by published or frozen results. Create a new grading scheme instead.',
                    ]);
                }
            }

            if ($validated['is_default'] ?? false) {
                GradingScheme::query()
                    ->where('id', '!=', $locked->id)
                    ->when(
                        ! empty($validated['program_id']),
                        fn ($q) => $q->where('program_id', (int) $validated['program_id']),
                        fn ($q) => $q->whereNull('program_id')
                    )
                    ->where('is_default', true)
                    ->update(['is_default' => false]);
            }

            $locked->update([
                'name' => trim((string) $validated['name']),
                'program_id' => ! empty($validated['program_id']) ? (int) $validated['program_id'] : null,
                'is_default' => (bool) ($validated['is_default'] ?? false),
                'min_exam_pass_percentage' => $validated['min_exam_pass_percentage'] ?? 40.00,
                'rounding_decimals' => (int) ($validated['rounding_decimals'] ?? 2),
                'supplementary_max_grade' => array_key_exists('supplementary_max_grade', $validated)
                    ? ($validated['supplementary_max_grade'] !== null && trim((string) $validated['supplementary_max_grade']) !== '' ? strtoupper(trim((string) $validated['supplementary_max_grade'])) : null)
                    : $locked->supplementary_max_grade,
                'retake_max_grade' => array_key_exists('retake_max_grade', $validated)
                    ? ($validated['retake_max_grade'] !== null && trim((string) $validated['retake_max_grade']) !== '' ? strtoupper(trim((string) $validated['retake_max_grade'])) : null)
                    : $locked->retake_max_grade,
                'description' => $validated['description'] ?? null,
                'is_active' => (bool) ($validated['is_active'] ?? true),
            ]);

            // Sync rules safely (forceDelete replaced rule grades cleanly to honor unique(['grading_scheme_id', 'grade']))
            $locked->rules()->withTrashed()->forceDelete();
            foreach ($validated['rules'] as $ruleData) {
                $locked->rules()->create([
                    'min_score' => round((float) $ruleData['min_score'], 2),
                    'max_score' => round((float) $ruleData['max_score'], 2),
                    'grade' => strtoupper(trim((string) $ruleData['grade'])),
                    'grade_point' => round((float) $ruleData['grade_point'], 2),
                    'classification' => isset($ruleData['classification']) && trim((string) $ruleData['classification']) !== ''
                        ? trim((string) $ruleData['classification'])
                        : null,
                    'is_passing' => (bool) ($ruleData['is_passing'] ?? false),
                ]);
            }

            app(ResultConsolidationService::class)->invalidateApprovalsForScheme(
                (int) $locked->id,
                "Grading scheme '{$locked->name}' updated",
                $request->user() ? (int) $request->user()->id : null
            );

            return $locked->fresh(['rules', 'program:id,code,name,level']);
        });

        return response()->json([
            'success' => true,
            'message' => 'Grading scheme updated successfully.',
            'data' => $updated,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function validateSchemePayload(Request $request, ?int $ignoreId = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('grading_schemes', 'name')->ignore($ignoreId)],
            'program_id' => ['nullable', 'integer', 'exists:programs,id'],
            'description' => ['nullable', 'string', 'max:500'],
            'is_default' => ['boolean'],
            'is_active' => ['boolean'],
            'min_exam_pass_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'rounding_decimals' => ['nullable', 'integer', 'min:0', 'max:2'],
            'supplementary_max_grade' => ['nullable', 'string', 'max:5'],
            'retake_max_grade' => ['nullable', 'string', 'max:5'],
            'rules' => ['required', 'array', 'min:1'],
            'rules.*.min_score' => ['required', 'numeric', 'min:0', 'max:100'],
            'rules.*.max_score' => ['required', 'numeric', 'max:100', 'gte:rules.*.min_score'],
            'rules.*.grade' => ['required', 'string', 'max:5'],
            'rules.*.grade_point' => ['required', 'numeric', 'min:0', 'max:10'],
            'rules.*.classification' => ['nullable', 'string', 'max:100'],
            'rules.*.is_passing' => ['boolean'],
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rules
     */
    protected function assertValidRuleRanges(array $rules): void
    {
        $seenGrades = [];
        foreach ($rules as $idx => $rule) {
            $gradeKey = strtoupper(trim((string) $rule['grade']));
            if (isset($seenGrades[$gradeKey])) {
                throw ValidationException::withMessages([
                    "rules.{$idx}.grade" => "Duplicate grade '{$gradeKey}' within the same grading scheme.",
                ]);
            }
            $seenGrades[$gradeKey] = true;
        }

        usort($rules, fn ($a, $b) => (float) $a['min_score'] <=> (float) $b['min_score']);
        for ($i = 0; $i < count($rules) - 1; $i++) {
            if ((float) $rules[$i]['max_score'] >= (float) $rules[$i + 1]['min_score']) {
                throw ValidationException::withMessages([
                    'rules' => 'Grading rules cannot overlap',
                ]);
            }
        }
    }
}
