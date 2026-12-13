<?php

namespace App\Services;

use App\Models\AdmissionApplication;
use App\Models\Setting;
use App\Models\StudentProfile;
use App\Models\StudentSemesterSummary;
use App\Models\StudentUnitResult;
use App\Models\Unit;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportService
{
    public function __construct(
        private ?FinanceReportService $financeReportService = null
    ) {}

    private function financeReports(): FinanceReportService
    {
        return $this->financeReportService ??= app(FinanceReportService::class);
    }

    public function getUnitPerformance(int $unitId, array $filters = [])
    {
        $query = StudentUnitResult::where('student_unit_results.unit_id', $unitId)
            ->where('student_unit_results.is_published', true)
            ->where('student_unit_results.result_status', '!=', 'withheld')
            ->join('student_profiles', 'student_unit_results.student_profile_id', '=', 'student_profiles.id')
            ->join('semesters', 'student_unit_results.semester_id', '=', 'semesters.id')
            ->whereNull('student_profiles.deleted_at')
            ->whereNull('semesters.deleted_at')
            ->select(
                DB::raw('COUNT(student_unit_results.id) as total_students'),
                DB::raw('AVG(student_unit_results.total_score) as average_score'),
                DB::raw('MAX(student_unit_results.total_score) as highest_score'),
                DB::raw('MIN(student_unit_results.total_score) as lowest_score'),
                DB::raw("SUM(CASE WHEN student_unit_results.result_status = 'pass' OR student_unit_results.grade_point > 0 THEN 1 ELSE 0 END) as pass_count"),
                DB::raw("SUM(CASE WHEN student_unit_results.result_status = 'fail' OR (student_unit_results.result_status NOT IN ('pass', 'absent', 'incomplete', 'withheld') AND student_unit_results.grade_point <= 0) THEN 1 ELSE 0 END) as fail_count"),
                DB::raw("SUM(CASE WHEN student_unit_results.result_status = 'absent' THEN 1 ELSE 0 END) as absent_count"),
                DB::raw("SUM(CASE WHEN student_unit_results.result_status = 'incomplete' THEN 1 ELSE 0 END) as incomplete_count")
            );

        if (! empty($filters['academic_year_id'])) {
            $query->where('semesters.academic_year_id', $filters['academic_year_id']);
        }
        if (! empty($filters['semester_id'])) {
            $query->where('student_unit_results.semester_id', $filters['semester_id']);
        }

        $stats = $query->first();

        $unit = Unit::findOrFail($unitId);
        $totalStudents = (int) ($stats->total_students ?? 0);
        $passCount = (int) ($stats->pass_count ?? 0);
        $failCount = (int) ($stats->fail_count ?? 0);

        return [
            'unit' => $unit,
            'stats' => $stats,
            'pass_rate' => $totalStudents > 0 ? round(($passCount / $totalStudents) * 100, 2) : 0,
            'fail_rate' => $totalStudents > 0 ? round(($failCount / $totalStudents) * 100, 2) : 0,
        ];
    }

    public function getInstitutionMetadata(): array
    {
        $settings = Setting::query()
            ->whereIn('key', [
                'institution_name',
                'institution_short_name',
                'institution_email',
                'institution_phone',
                'institution_address',
            ])
            ->pluck('value', 'key');

        return [
            'name' => (string) ($settings['institution_name'] ?? 'Emining Training Institute'),
            'short_name' => (string) ($settings['institution_short_name'] ?? 'EMI'),
            'email' => (string) ($settings['institution_email'] ?? 'info@emining.ac.ke'),
            'phone' => (string) ($settings['institution_phone'] ?? '+254700000000'),
            'address' => (string) ($settings['institution_address'] ?? 'Emining, Baringo County, Kenya'),
        ];
    }

    public function getStudentTranscript(int $studentId, bool $includeSensitivePii = false)
    {
        $student = StudentProfile::with(['program.department:id,code,name', 'intake:id,code,name'])->findOrFail($studentId);
        if (! $includeSensitivePii) {
            $student->makeHidden(['national_id', 'date_of_birth', 'phone', 'alternative_phone', 'address']);
        }

        $allStudentResults = StudentUnitResult::where('student_profile_id', $studentId)
            ->with(['unit', 'semester.academicYear'])
            ->get();

        // Strictly expose published, non-withheld results ONLY
        $publishedResults = $allStudentResults
            ->filter(fn (StudentUnitResult $r) => (bool) $r->is_published && $r->result_status !== 'withheld')
            ->sortBy(fn (StudentUnitResult $r) => sprintf(
                '%s-%08d-%s',
                $r->semester?->start_date?->format('Y-m-d') ?? '9999-12-31',
                (int) $r->semester_id,
                (string) ($r->unit?->code ?? '')
            ))
            ->values();

        $unpublishedSemesterIds = $allStudentResults
            ->filter(fn (StudentUnitResult $r) => ! $r->is_published)
            ->pluck('semester_id')
            ->unique()
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $resultsBySemester = $publishedResults->groupBy('semester_id');
        $publishedSemesterIds = $resultsBySemester->keys()->map(fn ($id) => (int) $id)->all();

        $rawSummaries = empty($publishedSemesterIds)
            ? collect()
            : StudentSemesterSummary::where('student_profile_id', $studentId)
                ->whereIn('semester_id', $publishedSemesterIds)
                ->with(['semester.academicYear', 'freezer:id,name,username'])
                ->get();

        $summaries = app(ResultConsolidationService::class)->maskSummariesForPublishedScope(
            $studentId,
            $publishedResults,
            $rawSummaries,
            $unpublishedSemesterIds
        )->sortBy(fn (StudentSemesterSummary $s) => sprintf(
            '%s-%08d',
            $s->semester?->start_date?->format('Y-m-d') ?? '9999-12-31',
            (int) $s->semester_id
        ))->values();

        $transcript = [];
        foreach ($summaries as $summary) {
            $transcript[] = [
                'summary' => $summary,
                'results' => $resultsBySemester->get($summary->semester_id, collect([]))->values(),
            ];
        }

        $summarizedSemesterIds = $summaries->pluck('semester_id')->map(fn ($id) => (int) $id)->all();
        foreach ($resultsBySemester as $semesterId => $semesterResults) {
            if (! in_array((int) $semesterId, $summarizedSemesterIds, true)) {
                $transcript[] = [
                    'summary' => null,
                    'results' => $semesterResults->values(),
                ];
            }
        }

        $cumAttempted = 0.0;
        $cumEarned = 0.0;
        $cumQuality = 0.0;
        $passedUnitsCount = 0;

        foreach ($publishedResults as $r) {
            if (! in_array($r->result_status, ['incomplete', 'absent', 'withheld'], true)) {
                $cumAttempted += (float) $r->credit_hours;
                $cumQuality += (float) $r->credit_points;
                if ($r->result_status === 'pass' || (float) $r->grade_point > 0) {
                    $cumEarned += (float) $r->credit_hours;
                    $passedUnitsCount++;
                }
            }
        }

        $latestChronologicalSummary = $summaries->last();
        $overallGpa = $latestChronologicalSummary
            ? round((float) $latestChronologicalSummary->cumulative_gpa, 2)
            : ($cumAttempted > 0 ? round($cumQuality / $cumAttempted, 2, PHP_ROUND_HALF_UP) : 0.0);
        $frozenSemestersCount = $summaries->filter(fn (StudentSemesterSummary $s) => (bool) $s->is_frozen_transcript)->count();
        $publishedSemestersCount = count($transcript);

        $admClean = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $student->admission_number));

        return [
            'has_profile' => true,
            'institution' => $this->getInstitutionMetadata(),
            'transcript_reference' => sprintf('TRN-%s-%d', $admClean ?: 'STU', $student->id),
            'generated_at' => now()->toIso8601String(),
            'student' => $student,
            'overall_summary' => [
                'published_semesters_count' => $publishedSemestersCount,
                'frozen_semesters_count' => $frozenSemestersCount,
                'all_semesters_frozen' => $publishedSemestersCount > 0 && $frozenSemestersCount === $publishedSemestersCount,
                'published_units_count' => $publishedResults->count(),
                'passed_units_count' => $passedUnitsCount,
                'total_credits_attempted' => $latestChronologicalSummary
                    ? round((float) $latestChronologicalSummary->cumulative_credits_attempted, 2)
                    : round($cumAttempted, 2),
                'total_credits_earned' => $latestChronologicalSummary
                    ? round((float) $latestChronologicalSummary->cumulative_credits_earned, 2)
                    : round($cumEarned, 2),
                'cumulative_gpa' => $overallGpa,
                'academic_standing' => $latestChronologicalSummary?->academic_standing ?? 'good_standing',
            ],
            'transcript' => $transcript,
        ];
    }

    public function streamStudentTranscriptCsv(int $studentId, bool $includeSensitivePii = false): StreamedResponse
    {
        $payload = $this->getStudentTranscript($studentId, $includeSensitivePii);
        /** @var StudentProfile $student */
        $student = $payload['student'];
        $institution = $payload['institution'];
        $overall = $payload['overall_summary'];
        $admSafe = strtolower((string) preg_replace('/[^A-Za-z0-9_-]/', '-', (string) $student->admission_number));
        $filename = sprintf('emining-transcript-%s.csv', trim($admSafe, '-') ?: $student->id);

        return response()->streamDownload(function () use ($payload, $student, $institution, $overall) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }

            // UTF-8 BOM for Excel compatibility
            fwrite($out, "\xEF\xBB\xBF");

            $putRow = function (array $cells) use ($out): void {
                fputcsv($out, array_map([$this, 'sanitizeCsvCell'], $cells));
            };

            $studentFullName = trim(implode(' ', array_filter([
                $student->first_name,
                $student->other_names,
                $student->last_name,
            ])));

            $putRow([$institution['name'].' — OFFICIAL ACADEMIC TRANSCRIPT']);
            $putRow(['Transcript Reference', $payload['transcript_reference'], 'Generated At', $payload['generated_at']]);
            $putRow(['Student Name', $studentFullName, 'Admission Number', (string) $student->admission_number]);
            $putRow([
                'Program',
                $student->program ? ($student->program->code.' — '.$student->program->name) : 'N/A',
                'Department',
                $student->program?->department?->name ?? 'N/A',
            ]);
            $putRow([
                'Cumulative GPA',
                number_format((float) $overall['cumulative_gpa'], 2, '.', ''),
                'Credits Earned / Attempted',
                number_format((float) $overall['total_credits_earned'], 2, '.', '').' / '.number_format((float) $overall['total_credits_attempted'], 2, '.', ''),
                'Academic Standing',
                (string) $overall['academic_standing'],
                'Official Seal Status',
                $overall['all_semesters_frozen'] ? 'FROZEN OFFICIAL RECORD' : 'PUBLISHED RECORD',
            ]);
            fputcsv($out, []);

            $putRow([
                'Academic Year',
                'Semester',
                'Unit Code',
                'Unit Title',
                'Credit Hours',
                'Total Score (%)',
                'Grade',
                'Grade Point',
                'Outcome',
                'Semester GPA',
                'Cumulative GPA',
                'Semester Standing',
                'Freeze Status',
            ]);

            foreach ($payload['transcript'] as $termBlock) {
                /** @var StudentSemesterSummary|null $sum */
                $sum = $termBlock['summary'];
                $results = $termBlock['results'];

                $semName = $sum?->semester?->name ?? $results->first()?->semester?->name ?? 'N/A';
                $ayName = $sum?->semester?->academicYear?->name ?? $results->first()?->semester?->academicYear?->name ?? 'N/A';
                $semGpa = $sum ? number_format((float) $sum->semester_gpa, 2, '.', '') : '0.00';
                $cumGpa = $sum ? number_format((float) $sum->cumulative_gpa, 2, '.', '') : '0.00';
                $standing = (string) ($sum?->academic_standing ?? 'good_standing');
                $freezeLabel = ($sum && $sum->is_frozen_transcript) ? 'Frozen' : 'Published';

                foreach ($results as $res) {
                    $putRow([
                        $ayName,
                        $semName,
                        (string) ($res->unit?->code ?? 'N/A'),
                        (string) ($res->unit?->name ?? 'N/A'),
                        number_format((float) $res->credit_hours, 2, '.', ''),
                        number_format((float) $res->total_score, 2, '.', ''),
                        (string) ($res->grade ?? ''),
                        number_format((float) $res->grade_point, 2, '.', ''),
                        (string) $res->result_status,
                        $semGpa,
                        $cumGpa,
                        $standing,
                        $freezeLabel,
                    ]);
                }
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache',
        ]);
    }

    public static function csvCell(mixed $value): string
    {
        $str = (string) ($value ?? '');
        if ($str !== '' && in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$str;
        }

        return $str;
    }

    private function sanitizeCsvCell(mixed $value): string
    {
        return self::csvCell($value);
    }

    protected function buildAttendanceDeficitQuery(float $resolvedThreshold, array $filters = []): \Illuminate\Database\Query\Builder
    {
        $perUnit = ($filters['scope'] ?? 'overall') === 'per_unit';

        $query = DB::table('attendance_records')
            ->join('attendance_sessions', 'attendance_records.attendance_session_id', '=', 'attendance_sessions.id')
            ->join('teacher_assignments', 'attendance_sessions.teacher_assignment_id', '=', 'teacher_assignments.id')
            ->join('student_profiles', 'attendance_records.student_profile_id', '=', 'student_profiles.id')
            ->leftJoin('programs', 'student_profiles.program_id', '=', 'programs.id')
            ->whereNull('student_profiles.deleted_at')
            ->whereNull('teacher_assignments.deleted_at');

        if ($perUnit) {
            $query->join('units', 'teacher_assignments.unit_id', '=', 'units.id')
                ->leftJoin('classes', 'teacher_assignments.class_group_id', '=', 'classes.id')
                ->whereNull('units.deleted_at')
                ->select(
                    'student_profiles.id as student_id',
                    'student_profiles.admission_number',
                    'student_profiles.first_name',
                    'student_profiles.last_name',
                    'programs.code as program_code',
                    'units.id as unit_id',
                    'units.code as unit_code',
                    'units.name as unit_name',
                    'classes.code as class_code',
                    DB::raw('COUNT(attendance_records.id) as total_sessions'),
                    DB::raw("SUM(CASE WHEN attendance_records.status != 'excused' THEN 1 ELSE 0 END) as sessions_expected"),
                    DB::raw("SUM(CASE WHEN attendance_records.status IN ('present', 'late') THEN 1 ELSE 0 END) as sessions_attended"),
                    DB::raw("SUM(CASE WHEN attendance_records.status = 'present' THEN 1 ELSE 0 END) as present_count"),
                    DB::raw("SUM(CASE WHEN attendance_records.status = 'late' THEN 1 ELSE 0 END) as late_count"),
                    DB::raw("SUM(CASE WHEN attendance_records.status = 'absent' THEN 1 ELSE 0 END) as absent_count"),
                    DB::raw("SUM(CASE WHEN attendance_records.status = 'excused' THEN 1 ELSE 0 END) as excused_count")
                )
                ->groupBy(
                    'student_profiles.id',
                    'student_profiles.admission_number',
                    'student_profiles.first_name',
                    'student_profiles.last_name',
                    'programs.code',
                    'units.id',
                    'units.code',
                    'units.name',
                    'classes.code'
                );
        } else {
            $query->select(
                'student_profiles.id as student_id',
                'student_profiles.admission_number',
                'student_profiles.first_name',
                'student_profiles.last_name',
                'programs.code as program_code',
                DB::raw('COUNT(attendance_records.id) as total_sessions'),
                DB::raw("SUM(CASE WHEN attendance_records.status != 'excused' THEN 1 ELSE 0 END) as sessions_expected"),
                DB::raw("SUM(CASE WHEN attendance_records.status IN ('present', 'late') THEN 1 ELSE 0 END) as sessions_attended"),
                DB::raw("SUM(CASE WHEN attendance_records.status = 'present' THEN 1 ELSE 0 END) as present_count"),
                DB::raw("SUM(CASE WHEN attendance_records.status = 'late' THEN 1 ELSE 0 END) as late_count"),
                DB::raw("SUM(CASE WHEN attendance_records.status = 'absent' THEN 1 ELSE 0 END) as absent_count"),
                DB::raw("SUM(CASE WHEN attendance_records.status = 'excused' THEN 1 ELSE 0 END) as excused_count")
            )
                ->groupBy(
                    'student_profiles.id',
                    'student_profiles.admission_number',
                    'student_profiles.first_name',
                    'student_profiles.last_name',
                    'programs.code'
                );
        }

        if (! empty($filters['academic_year_id'])) {
            $query->where('teacher_assignments.academic_year_id', (int) $filters['academic_year_id']);
        }
        if (! empty($filters['semester_id'])) {
            $query->where('teacher_assignments.semester_id', (int) $filters['semester_id']);
        }
        if (! empty($filters['department_id'])) {
            $query->where('programs.department_id', (int) $filters['department_id']);
        }
        if (! empty($filters['program_id'])) {
            $query->where('student_profiles.program_id', (int) $filters['program_id']);
        }
        if (! empty($filters['class_group_id'])) {
            $query->where('teacher_assignments.class_group_id', (int) $filters['class_group_id']);
        }
        if (! empty($filters['unit_id'])) {
            $query->where('teacher_assignments.unit_id', (int) $filters['unit_id']);
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('attendance_sessions.session_date', '>=', (string) $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('attendance_sessions.session_date', '<=', (string) $filters['date_to']);
        }
        if (! empty($filters['search'])) {
            $term = trim((string) $filters['search']);
            $query->where(function ($q) use ($term) {
                $q->where('student_profiles.admission_number', 'like', "%{$term}%")
                    ->orWhere('student_profiles.first_name', 'like', "%{$term}%")
                    ->orWhere('student_profiles.last_name', 'like', "%{$term}%");
            });
        }

        $safeThresholdSql = sprintf('%.2f', max(0.0, min(100.0, (float) $resolvedThreshold)));
        $query->havingRaw("SUM(CASE WHEN attendance_records.status != 'excused' THEN 1 ELSE 0 END) > 0 AND (SUM(CASE WHEN attendance_records.status IN ('present', 'late') THEN 1 ELSE 0 END) * 100.0 / SUM(CASE WHEN attendance_records.status != 'excused' THEN 1 ELSE 0 END)) < {$safeThresholdSql}");

        return $query->orderBy('student_profiles.admission_number');
    }

    /**
     * @return array<string, mixed>
     */
    protected function formatAttendanceDeficitRow(object $row, float $resolvedThreshold, bool $perUnit): array
    {
        $expected = (int) $row->sessions_expected;
        $attended = (int) $row->sessions_attended;
        $rate = $expected > 0 ? round(($attended / $expected) * 100, 1) : 0.0;
        $shortfall = round(max(0.0, $resolvedThreshold - $rate), 1);

        $item = [
            'student_id' => (int) $row->student_id,
            'admission_number' => $row->admission_number,
            'first_name' => $row->first_name,
            'last_name' => $row->last_name,
            'student_name' => trim($row->first_name.' '.$row->last_name),
            'program_code' => $row->program_code ?? null,
            'total_sessions' => (int) $row->total_sessions,
            'sessions_expected' => $expected,
            'sessions_attended' => $attended,
            'present' => (int) ($row->present_count ?? 0),
            'late' => (int) ($row->late_count ?? 0),
            'excused' => (int) $row->excused_count,
            'absent' => (int) $row->absent_count,
            'absent_count' => (int) $row->absent_count,
            'excused_count' => (int) $row->excused_count,
            'attendance_rate' => $rate,
            'threshold' => $resolvedThreshold,
            'shortfall_percentage' => $shortfall,
            'deficit_percentage' => $shortfall,
        ];

        if ($perUnit) {
            $item['unit_id'] = (int) $row->unit_id;
            $item['unit_code'] = $row->unit_code;
            $item['unit_name'] = $row->unit_name;
            $item['class_code'] = $row->class_code ?? null;
        }

        return $item;
    }

    public function getAttendanceDeficits(?float $threshold = null, array $filters = [])
    {
        $resolvedThreshold = $threshold ?? AttendanceService::getMinAttendanceThreshold();
        $perUnit = ($filters['scope'] ?? 'overall') === 'per_unit';
        $query = $this->buildAttendanceDeficitQuery($resolvedThreshold, $filters);

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 25)));
        $paginator = $query->paginate($perPage);
        $paginator->getCollection()->transform(fn ($row) => $this->formatAttendanceDeficitRow($row, $resolvedThreshold, $perUnit));

        return $paginator;
    }

    public function streamAttendanceDeficitCsv(?float $threshold = null, array $filters = []): StreamedResponse
    {
        $resolvedThreshold = $threshold ?? AttendanceService::getMinAttendanceThreshold();
        $perUnit = ($filters['scope'] ?? 'overall') === 'per_unit';
        $filename = sprintf('emining-attendance-deficit-%s.csv', now()->format('Ymd-His'));

        return response()->streamDownload(function () use ($filters, $perUnit, $resolvedThreshold) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF");
            $headers = $perUnit
                ? ['Admission No', 'Student Name', 'Program', 'Unit Code', 'Unit Name', 'Class', 'Total Sessions', 'Expected', 'Attended', 'Absent', 'Attendance %', 'Threshold %', 'Shortfall %']
                : ['Admission No', 'Student Name', 'Program', 'Total Sessions', 'Expected', 'Attended', 'Absent', 'Attendance %', 'Threshold %', 'Shortfall %'];
            fputcsv($out, $headers);

            $query = $this->buildAttendanceDeficitQuery($resolvedThreshold, $filters);
            foreach ($query->cursor() as $row) {
                $r = $this->formatAttendanceDeficitRow($row, $resolvedThreshold, $perUnit);
                $line = $perUnit
                    ? [
                        $this->sanitizeCsvCell($r['admission_number']),
                        $this->sanitizeCsvCell($r['student_name']),
                        $this->sanitizeCsvCell($r['program_code'] ?? ''),
                        $this->sanitizeCsvCell($r['unit_code'] ?? ''),
                        $this->sanitizeCsvCell($r['unit_name'] ?? ''),
                        $this->sanitizeCsvCell($r['class_code'] ?? ''),
                        $r['total_sessions'],
                        $r['sessions_expected'],
                        $r['sessions_attended'],
                        $r['absent_count'],
                        number_format((float) $r['attendance_rate'], 1),
                        number_format($resolvedThreshold, 1),
                        number_format((float) $r['shortfall_percentage'], 1),
                    ]
                    : [
                        $this->sanitizeCsvCell($r['admission_number']),
                        $this->sanitizeCsvCell($r['student_name']),
                        $this->sanitizeCsvCell($r['program_code'] ?? ''),
                        $r['total_sessions'],
                        $r['sessions_expected'],
                        $r['sessions_attended'],
                        $r['absent_count'],
                        number_format((float) $r['attendance_rate'], 1),
                        number_format($resolvedThreshold, 1),
                        number_format((float) $r['shortfall_percentage'], 1),
                    ];
                fputcsv($out, $line);
            }
            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache',
        ]);
    }

    public function getFeeCollection(array $filters = []): array
    {
        return $this->financeReports()->getFeeCollectionReport($filters);
    }

    public function getFeeDefaulters(array $filters = [], bool $includeSensitivePii = false)
    {
        return $this->financeReports()->getOutstandingBalancesReport($filters, legacyDefaultersFormat: true);
    }

    public function getEnrollmentStats(array $filters = [])
    {
        $query = StudentProfile::select(
            'program_id',
            'intake_id',
            DB::raw('COUNT(id) as active_students')
        )
            ->where('status', 'active')
            ->groupBy('program_id', 'intake_id')
            ->with(['program', 'intake']);

        if (! empty($filters['academic_year_id'])) {
            // Depending on how intakes relate to academic years
            $query->whereHas('intake', function ($q) use ($filters) {
                $q->where('academic_year_id', $filters['academic_year_id']);
            });
        }
        if (! empty($filters['program_id'])) {
            $query->where('program_id', $filters['program_id']);
        }
        if (! empty($filters['intake_id'])) {
            $query->where('intake_id', $filters['intake_id']);
        }

        return $query->get();
    }

    public function getAdmissionsFunnel(array $filters = [])
    {
        $query = AdmissionApplication::select('status', DB::raw('COUNT(id) as count'))
            ->groupBy('status');

        if (! empty($filters['intake_id'])) {
            $query->where('intake_id', (int) $filters['intake_id']);
        }
        if (! empty($filters['program_id'])) {
            $query->where('program_id', (int) $filters['program_id']);
        }
        if (! empty($filters['department_id'])) {
            $deptId = (int) $filters['department_id'];
            $query->whereHas('program', fn ($pq) => $pq->where('department_id', $deptId));
        }
        if (! empty($filters['academic_year_id'])) {
            $query->where('academic_year_id', (int) $filters['academic_year_id']);
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('created_at', '>=', (string) $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('created_at', '<=', (string) $filters['date_to']);
        }

        $results = $query->get();
        $total = (int) $results->sum('count');
        $byStatus = $results->pluck('count', 'status')->map(fn ($v) => (int) $v)->all();

        $funnel = [];
        foreach ($results as $result) {
            $funnel[] = [
                'status' => $result->status,
                'count' => (int) $result->count,
                'percentage' => $total > 0 ? round(((int) $result->count / $total) * 100, 2) : 0.0,
            ];
        }

        $submittedOrFurther = $total - (int) ($byStatus['draft'] ?? 0);
        $approvedOrFurther = (int) ($byStatus['approved'] ?? 0) + (int) ($byStatus['accepted'] ?? 0) + (int) ($byStatus['enrolled'] ?? 0);
        $acceptedOrFurther = (int) ($byStatus['accepted'] ?? 0) + (int) ($byStatus['enrolled'] ?? 0);
        $enrolled = (int) ($byStatus['enrolled'] ?? 0);
        $rejected = (int) ($byStatus['rejected'] ?? 0);
        $decided = $approvedOrFurther + $rejected;

        return [
            'total' => $total,
            'funnel' => $funnel,
            'conversion' => [
                'submitted_count' => $submittedOrFurther,
                'approved_count' => $approvedOrFurther,
                'accepted_count' => $acceptedOrFurther,
                'enrolled_count' => $enrolled,
                'rejected_count' => $rejected,
                'approval_rate' => $decided > 0 ? round(($approvedOrFurther / $decided) * 100, 1) : 0.0,
                'acceptance_rate' => $approvedOrFurther > 0 ? round(($acceptedOrFurther / $approvedOrFurther) * 100, 1) : 0.0,
                'enrollment_rate' => $acceptedOrFurther > 0 ? round(($enrolled / $acceptedOrFurther) * 100, 1) : 0.0,
                'overall_conversion_rate' => $submittedOrFurther > 0 ? round(($enrolled / $submittedOrFurther) * 100, 1) : 0.0,
            ],
        ];
    }
}
