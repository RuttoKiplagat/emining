<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreUnitRegistrationRequest;
use App\Http\Requests\UpdateUnitRegistrationRequest;
use App\Http\Resources\UnitRegistrationResource;
use App\Models\StudentProfile;
use App\Models\UnitRegistration;
use App\Services\UnitRegistrationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UnitRegistrationController extends Controller
{
    public function __construct(private UnitRegistrationService $registrationService) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', UnitRegistration::class);

        $result = $this->registrationService->list($request->all(), $request->user());

        return UnitRegistrationResource::collection($result['items'])->additional([
            'success' => true,
            'message' => 'Registrations retrieved successfully.',
            'stats' => $result['stats'],
        ]);
    }

    public function eligibleUnits(Request $request): JsonResponse
    {
        $this->authorize('create', UnitRegistration::class);

        $validated = $request->validate([
            'student_profile_id' => ['nullable', 'integer', 'exists:student_profiles,id'],
            'academic_year_id' => ['required', 'integer', 'exists:academic_years,id'],
            'semester_id' => ['required', 'integer', 'exists:semesters,id'],
        ]);

        $user = $request->user();
        $canManage = $user->isSuperAdmin() || $user->hasPermission('registrations.manage');

        if ($canManage && ! empty($validated['student_profile_id'])) {
            $student = StudentProfile::findOrFail((int) $validated['student_profile_id']);
        } elseif (! $canManage) {
            if (! $user->studentProfile) {
                abort(403, 'Unauthorized. Student profile not linked.');
            }
            if (! empty($validated['student_profile_id']) && (int) $validated['student_profile_id'] !== (int) $user->studentProfile->id) {
                abort(403, 'Unauthorized. You can only inspect eligible units for your own profile.');
            }
            $student = $user->studentProfile;
        } else {
            abort(422, 'A student_profile_id is required.');
        }

        $payload = $this->registrationService->getEligibleUnits(
            $student,
            (int) $validated['academic_year_id'],
            (int) $validated['semester_id']
        );

        return response()->json([
            'success' => true,
            'message' => 'Eligible units retrieved successfully.',
            'data' => $payload,
        ]);
    }

    public function store(StoreUnitRegistrationRequest $request): JsonResponse
    {
        $this->authorize('create', UnitRegistration::class);

        $student = StudentProfile::findOrFail((int) $request->student_profile_id);
        $user = $request->user();
        $canManage = $user->isSuperAdmin() || $user->hasPermission('registrations.manage');

        // Extra IDOR check for students (including unlinked student accounts)
        if (! $canManage) {
            if (! $user->studentProfile || (int) $user->studentProfile->id !== (int) $student->id) {
                abort(403, 'Unauthorized. You can only register your own units.');
            }
        }

        $registration = $this->registrationService->createRegistration($student, $request->validated(), $user);

        return (new UnitRegistrationResource($registration))
            ->additional(['success' => true, 'message' => 'Registration saved successfully.'])
            ->response()
            ->setStatusCode(201);
    }

    public function show(UnitRegistration $unitRegistration)
    {
        $this->authorize('view', $unitRegistration);

        return (new UnitRegistrationResource($this->registrationService->loadFullRelations($unitRegistration)))
            ->additional(['success' => true, 'message' => 'Registration retrieved successfully.']);
    }

    public function update(UpdateUnitRegistrationRequest $request, UnitRegistration $unitRegistration)
    {
        $this->authorize('update', $unitRegistration);

        $updated = $this->registrationService->updateRegistration($unitRegistration, $request->validated(), $request->user());

        return (new UnitRegistrationResource($updated))
            ->additional(['success' => true, 'message' => 'Registration updated successfully.']);
    }

    public function updateStatus(Request $request, UnitRegistration $unitRegistration)
    {
        $this->authorize('updateStatus', $unitRegistration);

        $validated = $request->validate([
            'status' => ['required', 'string', 'in:draft,submitted,approved,rejected'],
            'remarks' => ['nullable', 'string', 'max:1000'],
        ]);

        $updated = $this->registrationService->updateStatus(
            $unitRegistration,
            $validated['status'],
            $validated['remarks'] ?? null,
            $request->user()
        );

        return (new UnitRegistrationResource($updated))
            ->additional(['success' => true, 'message' => 'Registration status updated successfully.']);
    }

    public function submit(UnitRegistration $unitRegistration)
    {
        $this->authorize('submit', $unitRegistration);
        $registration = $this->registrationService->submitRegistration($unitRegistration);

        return (new UnitRegistrationResource($registration))
            ->additional(['success' => true, 'message' => 'Registration submitted successfully.']);
    }

    public function approve(UnitRegistration $unitRegistration)
    {
        $this->authorize('approve', $unitRegistration);
        $registration = $this->registrationService->approveRegistration($unitRegistration, (int) request()->user()->id);

        return (new UnitRegistrationResource($registration))
            ->additional(['success' => true, 'message' => 'Registration approved successfully.']);
    }

    public function reject(Request $request, UnitRegistration $unitRegistration)
    {
        $this->authorize('reject', $unitRegistration);
        $request->validate(['remarks' => 'required|string|max:1000']);
        $registration = $this->registrationService->rejectRegistration($unitRegistration, (string) $request->remarks);

        return (new UnitRegistrationResource($registration))
            ->additional(['success' => true, 'message' => 'Registration rejected successfully.']);
    }
}
