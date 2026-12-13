<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Role;
use App\Models\StudentAccount;
use App\Models\StudentEnrollment;
use App\Models\UnitRegistration;
use App\Models\User;
use App\Services\StudentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function index(Request $request)
    {
        if (! $request->user()->hasPermission('users.view')) {
            abort(403);
        }

        $query = User::with('roles')->latest();
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('username', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        return response()->json($query->paginate(15));
    }

    public function store(Request $request)
    {
        if (! $request->user()->hasPermission('users.create')) {
            abort(403);
        }

        $rules = [
            'name' => 'required|string|max:255',
            'username' => 'required|string|max:100|unique:users',
            'email' => 'nullable|email|max:255|unique:users',
            'password' => 'required|string|min:8',
            'is_active' => 'sometimes|boolean',
        ];

        if ($request->has('roles')) {
            $rules['roles'] = 'array';
            $rules['roles.*'] = 'exists:roles,id';
        }

        $validated = $request->validate($rules);

        if (isset($validated['roles'])) {
            if (! $request->user()->hasPermission('users.manage_roles')) {
                abort(403, 'You do not have permission to assign roles.');
            }

            if (! $request->user()->isSuperAdmin()) {
                $superAdminRole = Role::where('slug', 'super_admin')->first();
                if ($superAdminRole && in_array($superAdminRole->id, $validated['roles'])) {
                    abort(403, 'You cannot assign the Super Administrator role.');
                }

                // Prevent privilege escalation: callers cannot assign roles granting permissions they do not hold
                $callerPermIds = $request->user()->getAllPermissions()->pluck('id')->all();
                $requestedPermIds = Role::with('permissions:id')
                    ->whereIn('id', $validated['roles'])
                    ->get()
                    ->flatMap(fn ($role) => $role->permissions->pluck('id'))
                    ->unique()
                    ->all();
                if (! empty(array_diff($requestedPermIds, $callerPermIds))) {
                    abort(403, 'You cannot assign roles containing permissions you do not possess.');
                }
            }
        }

        $roles = $validated['roles'] ?? null;
        unset($validated['roles']);

        $validated['password'] = Hash::make($validated['password']);
        if (! isset($validated['is_active'])) {
            $validated['is_active'] = true;
        }

        $user = DB::transaction(function () use ($validated, $roles, $request) {
            $created = User::create($validated);

            if ($roles !== null && $request->user()->hasPermission('users.manage_roles')) {
                $created->roles()->sync($roles);
                Cache::forget('user_'.$created->id.'_permissions');
            }

            return $created;
        });

        return response()->json(['message' => 'User created successfully', 'data' => $user->load('roles')]);
    }

    public function show(Request $request, User $user)
    {
        if (! $request->user()->hasPermission('users.view')) {
            abort(403);
        }

        return response()->json(['data' => $user->load('roles', 'directPermissions')]);
    }

    public function update(Request $request, User $user)
    {
        if (! $request->user()->hasPermission('users.update')) {
            abort(403);
        }

        // Unconditionally protect Super Administrator accounts from modification by non-Super Admins
        if (! $request->user()->isSuperAdmin() && $user->hasRole('super_admin')) {
            abort(403, 'You cannot modify a Super Administrator.');
        }

        $rules = [
            'name' => 'required|string|max:255',
            'username' => ['required', 'string', 'max:100', Rule::unique('users')->ignore($user->id)],
            'email' => ['nullable', 'email', 'max:255', Rule::unique('users')->ignore($user->id)],
            'password' => 'nullable|string|min:8',
            'is_active' => 'sometimes|boolean',
        ];

        if ($request->has('roles')) {
            $rules['roles'] = 'array';
            $rules['roles.*'] = 'exists:roles,id';
        }

        $validated = $request->validate($rules);

        if (isset($validated['roles'])) {
            if (! $request->user()->hasPermission('users.manage_roles')) {
                abort(403, 'You do not have permission to manage roles.');
            }

            if (! $request->user()->isSuperAdmin()) {
                $superAdminRole = Role::where('slug', 'super_admin')->first();
                if ($superAdminRole) {
                    if ($user->hasRole('super_admin')) {
                        abort(403, 'You cannot modify a Super Administrator.');
                    }
                    if (in_array($superAdminRole->id, $validated['roles'])) {
                        abort(403, 'You cannot assign the Super Administrator role.');
                    }
                }

                $callerPermIds = $request->user()->getAllPermissions()->pluck('id')->all();
                $requestedPermIds = Role::with('permissions:id')
                    ->whereIn('id', $validated['roles'])
                    ->get()
                    ->flatMap(fn ($role) => $role->permissions->pluck('id'))
                    ->unique()
                    ->all();
                if (! empty(array_diff($requestedPermIds, $callerPermIds))) {
                    abort(403, 'You cannot assign roles containing permissions you do not possess.');
                }
            }
        }

        // Non-super admins cannot modify accounts holding administrative/governance permissions they do not possess
        if (! $this->callerCoversTargetGovernancePermissions($request->user(), $user)) {
            abort(403, 'You cannot modify an account holding permissions you do not possess.');
        }

        $roles = $validated['roles'] ?? null;
        unset($validated['roles']);

        $passwordChanged = ! empty($validated['password']);
        if ($passwordChanged) {
            $validated['password'] = Hash::make($validated['password']);
            $validated['password_changed_at'] = now();
        } else {
            unset($validated['password']);
        }

        DB::transaction(function () use ($user, $validated, $passwordChanged, $roles, $request) {
            $user->update($validated);

            if ($passwordChanged || (array_key_exists('is_active', $validated) && ! $validated['is_active'])) {
                $user->tokens()->delete();
            }

            if ($roles !== null && $request->user()->hasPermission('users.manage_roles')) {
                $user->roles()->sync($roles);
                Cache::forget('user_'.$user->id.'_permissions');
            }
        });

        return response()->json(['message' => 'User updated successfully', 'data' => $user->fresh()->load('roles')]);
    }

    public function destroy(Request $request, User $user)
    {
        if (! $request->user()->hasPermission('users.delete')) {
            abort(403);
        }
        if ((int) $user->id === (int) $request->user()->id) {
            abort(400, 'Cannot delete yourself');
        }

        if (! $request->user()->isSuperAdmin()) {
            if ($user->hasRole('super_admin')) {
                abort(403, 'Cannot delete a Super Administrator');
            }
            if (! $this->callerCoversTargetGovernancePermissions($request->user(), $user)) {
                abort(403, 'You cannot delete an account holding permissions you do not possess.');
            }
        }

        if ($studentProfile = $user->studentProfile()->withTrashed()->first()) {
            $hasFinanceOrAcademic = Invoice::where('student_profile_id', $studentProfile->id)->exists()
                || Payment::where('student_profile_id', $studentProfile->id)->exists()
                || StudentEnrollment::where('student_profile_id', $studentProfile->id)->exists()
                || UnitRegistration::where('student_profile_id', $studentProfile->id)->exists()
                || StudentAccount::withTrashed()
                    ->where('student_profile_id', $studentProfile->id)
                    ->where(fn ($q) => $q->where('total_billed', '>', 0)->orWhere('total_paid', '>', 0)->orWhere('balance', '!=', 0))
                    ->exists();

            if ($hasFinanceOrAcademic) {
                return response()->json([
                    'message' => 'Cannot delete user: linked student profile has protected enrollment, academic, or financial records.',
                    'errors' => ['user' => ['User has protected student academic or financial history.']],
                ], 422);
            }
        }

        DB::transaction(function () use ($user) {
            if ($profile = $user->studentProfile) {
                app(StudentService::class)->deleteStudent($profile);
            }
            $user->tokens()->delete();
            $user->delete();
        });

        return response()->json(['message' => 'User deleted successfully']);
    }

    /**
     * Check whether a non-super-admin caller possesses every non-portal/non-classroom permission held by the target user.
     */
    protected function callerCoversTargetGovernancePermissions(User $caller, User $target): bool
    {
        if ($caller->isSuperAdmin() || (int) $caller->id === (int) $target->id) {
            return true;
        }

        $selfOrClassroomSlugs = [
            'students.view_own',
            'students.update_own_profile',
            'students.view_assigned',
            'teachers.view_own',
            'teachers.update_own_profile',
            'registrations.register_own',
            'attendance.view_own',
            'attendance.record',
            'attendance.take',
            'assessments.view_own',
            'assessments.manage',
            'results.view_own',
            'finance.view_own',
            'examinations.enter_marks',
            'exams.enter_marks',
        ];

        $callerPermSlugs = $caller->getAllPermissions()->pluck('slug')->all();
        $targetGovernanceSlugs = $target->getAllPermissions()
            ->pluck('slug')
            ->reject(fn (string $slug) => in_array($slug, $selfOrClassroomSlugs, true))
            ->all();

        return empty(array_diff($targetGovernanceSlugs, $callerPermSlugs));
    }
}
