<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\UnitRegistration;
use App\Models\StudentProfile;
use App\Services\UnitRegistrationService;
use App\Http\Requests\StoreUnitRegistrationRequest;
use App\Http\Resources\UnitRegistrationResource;
use Illuminate\Http\Request;

class UnitRegistrationController extends Controller
{
    public function __construct(private UnitRegistrationService $registrationService) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', UnitRegistration::class);
        $user = $request->user();
        
        $query = UnitRegistration::with(['studentProfile', 'items.unit']);
        
        if (!$user->hasPermission('registrations.view_all')) {
            $query->where('student_profile_id', $user->studentProfile?->id);
        }
        
        $registrations = $query->paginate();
        return UnitRegistrationResource::collection($registrations)->additional(['success' => true, 'message' => 'Registrations retrieved successfully.']);
    }

    public function store(StoreUnitRegistrationRequest $request)
    {
        $this->authorize('create', UnitRegistration::class);
        
        $student = StudentProfile::findOrFail($request->student_profile_id);
        
        // Extra IDOR check for students
        if (request()->user()->hasPermission('registrations.register_own') && !request()->user()->hasPermission('registrations.manage')) {
            if (request()->user()->studentProfile && request()->user()->studentProfile->id !== $student->id) {
                abort(403, 'Unauthorized. You can only register your own units.');
            }
        }

        $registration = $this->registrationService->createRegistration($student, $request->validated());
        return (new UnitRegistrationResource($registration->load(['studentProfile', 'items.unit'])))
            ->additional(['success' => true, 'message' => 'Registration saved successfully.'])
            ->response()
            ->setStatusCode(201);
    }

    public function show(UnitRegistration $unitRegistration)
    {
        $this->authorize('view', $unitRegistration);
        return (new UnitRegistrationResource($unitRegistration->load(['studentProfile', 'items.unit'])))
            ->additional(['success' => true, 'message' => 'Registration retrieved successfully.']);
    }

    public function submit(UnitRegistration $unitRegistration)
    {
        $this->authorize('submit', $unitRegistration);
        $registration = $this->registrationService->submitRegistration($unitRegistration);
        return (new UnitRegistrationResource($registration))->additional(['success' => true, 'message' => 'Registration submitted successfully.']);
    }

    public function approve(UnitRegistration $unitRegistration)
    {
        $this->authorize('approve', $unitRegistration);
        $registration = $this->registrationService->approveRegistration($unitRegistration, request()->user()->id);
        return (new UnitRegistrationResource($registration))->additional(['success' => true, 'message' => 'Registration approved successfully.']);
    }

    public function reject(Request $request, UnitRegistration $unitRegistration)
    {
        $this->authorize('reject', $unitRegistration);
        $request->validate(['remarks' => 'required|string']);
        $registration = $this->registrationService->rejectRegistration($unitRegistration, $request->remarks);
        return (new UnitRegistrationResource($registration))->additional(['success' => true, 'message' => 'Registration rejected successfully.']);
    }
}