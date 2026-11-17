<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Str;
use Exception;

class AuthService
{
    protected AuditService $auditService;

    public function __construct(AuditService $auditService)
    {
        $this->auditService = $auditService;
    }

    /**
     * Authenticate user.
     *
     * @throws AuthenticationException
     * @throws Exception
     */
    public function login(string $username, string $password, bool $remember = false): array
    {
        $user = User::where('username', $username)->first();

        if (!$user) {
            throw new AuthenticationException('Invalid credentials.');
        }

        if (!$user->is_active) {
            $this->auditService->logAuth('failed_login', $user, 'User is inactive.');
            throw new Exception('Account is disabled. Please contact support.', 403);
        }

        if ($user->isLocked()) {
            $this->auditService->logAuth('failed_login', $user, 'User is locked.');
            throw new Exception('Account is temporarily locked due to too many failed login attempts. Please try again later.', 423);
        }

        if (!Hash::check($password, $user->password)) {
            $user->incrementFailedLogins();
            $this->auditService->logAuth('failed_login', $user, 'Invalid password.');
            throw new AuthenticationException('Invalid credentials.');
        }

        // Success
        $user->update([
            'failed_login_attempts' => 0,
            'last_login_at' => now(),
            'last_login_ip' => request()->ip(),
        ]);

        $token = $user->createToken('auth_token')->plainTextToken;

        $this->auditService->logAuth('login', $user);

        return [
            'token' => $token,
            'user' => array_merge(
                $user->only(['id', 'username', 'name', 'email', 'is_active', 'last_login_at']),
                ['student_profile_id' => $user->studentProfile?->id],
                ['teacher_profile_id' => $user->teacherProfile?->id]
            ),
            'roles' => $user->roles->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'slug' => $r->slug]),
            'permissions' => $user->getAllPermissions()->pluck('slug')->values()->all(),
        ];
    }

    /**
     * Logout user.
     */
    public function logout(User $user): void
    {
        $user->currentAccessToken()->delete();
        $this->auditService->logAuth('logout', $user);
    }

    /**
     * Get authenticated user with roles and permissions.
     */
    public function getAuthenticatedUser(User $user): array
    {
        return [
            'user' => array_merge(
                $user->only(['id', 'username', 'name', 'email', 'is_active', 'last_login_at']),
                ['student_profile_id' => $user->studentProfile?->id],
                ['teacher_profile_id' => $user->teacherProfile?->id]
            ),
            'roles' => $user->roles->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'slug' => $r->slug]),
            'permissions' => $user->getAllPermissions()->pluck('slug')->values()->all(),
        ];
    }

    /**
     * Change user password.
     *
     * @throws Exception
     */
    public function changePassword(User $user, string $currentPassword, string $newPassword): void
    {
        if (!Hash::check($currentPassword, $user->password)) {
            throw new Exception('Current password does not match.', 400);
        }

        $user->update([
            'password' => Hash::make($newPassword),
            'password_changed_at' => now(),
        ]);

        $this->auditService->logAuth('password_change', $user);
    }

    /**
     * Send password reset link.
     *
     * @throws Exception
     */
    public function sendPasswordResetLink(string $email): void
    {
        $user = User::where('email', $email)->first();

        if ($user) {
            $this->auditService->logAuth('password_reset_request', $user);
        }

        $status = Password::sendResetLink(['email' => $email]);

        if ($status !== Password::RESET_LINK_SENT) {
            throw new Exception(__($status), 400);
        }
    }

    /**
     * Reset password.
     *
     * @throws Exception
     */
    public function resetPassword(string $email, string $token, string $password): void
    {
        $user = User::where('email', $email)->first();
        
        $status = Password::reset(
            ['email' => $email, 'token' => $token, 'password' => $password, 'password_confirmation' => $password],
            function ($user, $password) {
                $user->forceFill([
                    'password' => Hash::make($password),
                    'password_changed_at' => now(),
                ])->setRememberToken(Str::random(60));

                $user->save();
            }
        );

        if ($status === Password::PASSWORD_RESET) {
            if ($user) {
                $this->auditService->logAuth('password_reset', $user);
            }
        } else {
            throw new Exception(__($status), 400);
        }
    }
}
