<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Profile\UpdateProfileRequest;
use App\Models\User;
use App\Services\AuditService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProfileController extends Controller
{
    use ApiResponse;

    public function __construct(protected AuditService $auditService) {}

    /**
     * Return the authenticated user's complete self-service profile.
     */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();

        return $this->successResponse(
            $this->serializeProfile($user),
            'Profile retrieved successfully'
        );
    }

    /**
     * Update only permitted personal information for the authenticated user.
     */
    public function update(UpdateProfileRequest $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validated();

        DB::transaction(function () use ($user, $validated) {
            $oldValues = [
                'name' => $user->name,
                'email' => $user->email,
            ];

            $user->name = trim($validated['name']);
            if (array_key_exists('email', $validated)) {
                $user->email = $validated['email'] !== '' ? $validated['email'] : null;
            }
            $user->save();

            $newValues = [
                'name' => $user->name,
                'email' => $user->email,
            ];

            $studentProfile = $user->studentProfile;
            if ($studentProfile) {
                $studentChanges = [];
                foreach (['phone', 'alternative_phone', 'address'] as $field) {
                    if (array_key_exists($field, $validated)) {
                        $oldValues["student_{$field}"] = $studentProfile->{$field};
                        $studentChanges[$field] = $validated[$field] !== '' ? $validated[$field] : null;
                        $newValues["student_{$field}"] = $studentChanges[$field];
                    }
                }
                if (! empty($studentChanges)) {
                    $studentProfile->update($studentChanges);
                }
            }

            $teacherProfile = $user->teacherProfile;
            if ($teacherProfile) {
                $teacherChanges = [];
                foreach (['phone', 'address'] as $field) {
                    if (array_key_exists($field, $validated)) {
                        $oldValues["teacher_{$field}"] = $teacherProfile->{$field};
                        $teacherChanges[$field] = $validated[$field] !== '' ? $validated[$field] : null;
                        $newValues["teacher_{$field}"] = $teacherChanges[$field];
                    }
                }
                if (! empty($teacherChanges)) {
                    $teacherProfile->update($teacherChanges);
                }
            }

            $this->auditService->log(
                'profile_updated',
                $user,
                $oldValues,
                $newValues,
                'Authenticated user updated personal profile information.'
            );
        });

        return $this->successResponse(
            $this->serializeProfile($user->fresh()),
            'Profile updated successfully'
        );
    }

    /**
     * Build a safe, role-aware profile payload (never exposing secrets).
     *
     * @return array<string, mixed>
     */
    protected function serializeProfile(User $user): array
    {
        $user->load([
            'roles:id,name,slug',
            'studentProfile.program:id,department_id,code,name,level,duration_months,is_active',
            'studentProfile.program.department:id,code,name,is_active',
            'studentProfile.intake:id,name',
            'studentProfile.classes' => fn ($q) => $q
                ->with(['academicYear:id,code,name', 'semester:id,code,name'])
                ->orderByDesc('class_student.created_at'),
            'teacherProfile.departments:id,code,name',
            'teacherProfile.assignments' => fn ($q) => $q
                ->where('status', 'active')
                ->with([
                    'unit:id,code,name',
                    'classGroup:id,code,name',
                    'academicYear:id,code,name',
                    'semester:id,code,name',
                ])
                ->orderByDesc('id'),
        ]);

        $student = $user->studentProfile;
        $teacher = $user->teacherProfile;

        $editableFields = ['name', 'email'];
        if ($student) {
            $editableFields = array_values(array_unique(array_merge($editableFields, ['phone', 'alternative_phone', 'address'])));
        }
        if ($teacher) {
            $editableFields = array_values(array_unique(array_merge($editableFields, ['phone', 'address'])));
        }

        return [
            'user' => [
                'id' => $user->id,
                'username' => $user->username,
                'name' => $user->name,
                'email' => $user->email,
                'is_active' => (bool) $user->is_active,
                'must_change_password' => (bool) $user->must_change_password,
                'last_login_at' => $user->last_login_at?->toIso8601String(),
                'password_changed_at' => $user->password_changed_at?->toIso8601String(),
                'created_at' => $user->created_at?->toIso8601String(),
                'updated_at' => $user->updated_at?->toIso8601String(),
                'student_profile_id' => $student?->id,
                'teacher_profile_id' => $teacher?->id,
            ],
            'roles' => $user->roles->map(fn ($r) => [
                'id' => $r->id,
                'name' => $r->name,
                'slug' => $r->slug,
            ])->values()->all(),
            'student_profile' => $student ? [
                'id' => $student->id,
                'admission_number' => $student->admission_number,
                'first_name' => $student->first_name,
                'last_name' => $student->last_name,
                'other_names' => $student->other_names,
                'date_of_birth' => $student->date_of_birth?->format('Y-m-d'),
                'gender' => $student->gender,
                'national_id' => $student->national_id,
                'phone' => $student->phone,
                'alternative_phone' => $student->alternative_phone,
                'address' => $student->address,
                'status' => $student->status instanceof \BackedEnum ? $student->status->value : $student->status,
                'admission_date' => $student->created_at?->format('Y-m-d'),
                'department' => $student->program?->department ? [
                    'id' => $student->program->department->id,
                    'code' => $student->program->department->code,
                    'name' => $student->program->department->name,
                    'is_active' => (bool) $student->program->department->is_active,
                ] : null,
                'program' => $student->program ? [
                    'id' => $student->program->id,
                    'code' => $student->program->code,
                    'name' => $student->program->name,
                    'level' => $student->program->level,
                    'duration_months' => (int) ($student->program->duration_months ?? 0),
                    'is_active' => (bool) ($student->program->is_active ?? true),
                ] : null,
                'active_class' => ($activeCls = $student->classes->first(fn ($c) => ($c->pivot?->status ?? 'active') === 'active')) ? [
                    'id' => $activeCls->id,
                    'code' => $activeCls->code,
                    'name' => $activeCls->name,
                    'academic_year' => $activeCls->academicYear?->name,
                    'semester' => $activeCls->semester?->name,
                    'enrollment_status' => $activeCls->pivot?->status ?? 'active',
                ] : null,
                'intake' => $student->intake ? [
                    'id' => $student->intake->id,
                    'name' => $student->intake->name,
                ] : null,
            ] : null,
            'teacher_profile' => $teacher ? [
                'id' => $teacher->id,
                'employee_number' => $teacher->employee_number,
                'first_name' => $teacher->first_name,
                'last_name' => $teacher->last_name,
                'other_names' => $teacher->other_names,
                'date_of_birth' => $teacher->date_of_birth?->format('Y-m-d'),
                'gender' => $teacher->gender,
                'national_id' => $teacher->national_id,
                'phone' => $teacher->phone,
                'address' => $teacher->address,
                'hire_date' => $teacher->hire_date?->format('Y-m-d'),
                'qualifications' => $teacher->qualifications,
                'status' => $teacher->status instanceof \BackedEnum ? $teacher->status->value : $teacher->status,
                'departments' => $teacher->departments->map(fn ($d) => [
                    'id' => $d->id,
                    'code' => $d->code,
                    'name' => $d->name,
                ])->values()->all(),
                'responsibilities_summary' => [
                    'total_assignments' => $teacher->assignments->count(),
                    'distinct_classes' => $teacher->assignments->pluck('class_group_id')->filter()->unique()->count(),
                    'distinct_units' => $teacher->assignments->pluck('unit_id')->filter()->unique()->count(),
                    'assignments' => $teacher->assignments->take(8)->map(fn ($a) => [
                        'id' => $a->id,
                        'unit_code' => $a->unit?->code,
                        'unit_name' => $a->unit?->name,
                        'class_code' => $a->classGroup?->code,
                        'class_name' => $a->classGroup?->name,
                        'semester_name' => $a->semester?->name,
                        'academic_year_name' => $a->academicYear?->name,
                    ])->values()->all(),
                ],
            ] : null,
            'editable_fields' => $editableFields,
            'supports_photo' => false,
            'unread_notifications_count' => $user->unreadNotifications()->count(),
        ];
    }
}
