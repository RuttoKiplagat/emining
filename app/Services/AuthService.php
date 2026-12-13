<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Exception;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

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

        if (! $user) {
            throw new AuthenticationException('Invalid credentials.');
        }

        $passwordMatches = Hash::check($password, $user->password);

        if (! $passwordMatches) {
            if ($user->is_active && ! $user->isLocked()) {
                $user->incrementFailedLogins();
            }
            $this->auditService->logAuth('failed_login', $user, 'Invalid password.');
            throw new AuthenticationException('Invalid credentials.');
        }

        if (! $user->is_active) {
            $this->auditService->logAuth('failed_login', $user, 'User is inactive.');
            throw new Exception('Account is disabled. Please contact support.', 403);
        }

        if ($user->isLocked()) {
            $this->auditService->logAuth('failed_login', $user, 'User is locked.');
            throw new Exception('Account is temporarily locked due to too many failed login attempts. Please try again later.', 423);
        }

        // Success
        $user->update([
            'failed_login_attempts' => 0,
            'locked_until' => null,
            'last_login_at' => now(),
            'last_login_ip' => request()->ip(),
        ]);

        $expiresAt = $remember ? now()->addDays(7) : now()->addHours(24);
        $token = $user->createToken('auth_token', ['*'], $expiresAt)->plainTextToken;
        $user->loadMissing(['roles:id,name,slug', 'studentProfile:id,user_id', 'teacherProfile:id,user_id']);

        $this->auditService->logAuth('login', $user);

        return [
            'token' => $token,
            'expires_at' => $expiresAt->toIso8601String(),
            'user' => array_merge(
                $user->only(['id', 'username', 'name', 'email', 'is_active', 'must_change_password', 'last_login_at']),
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
        $token = $user->currentAccessToken();
        if ($token && method_exists($token, 'delete')) {
            $token->delete();
        }
        $this->auditService->logAuth('logout', $user);
    }

    /**
     * Get authenticated user with roles and permissions.
     */
    public function getAuthenticatedUser(User $user): array
    {
        $user->loadMissing(['roles:id,name,slug', 'studentProfile:id,user_id', 'teacherProfile:id,user_id']);

        return [
            'user' => array_merge(
                $user->only(['id', 'username', 'name', 'email', 'is_active', 'must_change_password', 'last_login_at']),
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
        if (! Hash::check($currentPassword, $user->password)) {
            throw new Exception('Current password does not match.', 400);
        }

        $user->update([
            'password' => Hash::make($newPassword),
            'password_changed_at' => now(),
            'must_change_password' => false,
        ]);

        // Revoke all other active sessions while preserving the caller's current token
        $currentToken = $user->currentAccessToken();
        $currentTokenId = is_object($currentToken) && isset($currentToken->id) ? $currentToken->id : null;
        if ($currentTokenId !== null) {
            $user->tokens()->where('id', '!=', $currentTokenId)->delete();
        } else {
            $user->tokens()->delete();
        }

        $this->auditService->logAuth('password_change', $user);

        app(NotificationDispatchService::class)->notifyUser(
            $user,
            'Password Updated',
            'Your account password was changed successfully. Contact an administrator immediately if you did not initiate this change.',
            'security',
            '/profile',
            'info'
        );
    }

    /**
     * Send password reset link.
     *
     * @throws Exception
     */
    public function sendPasswordResetLink(string $email): void
    {
        $user = User::where('email', $email)->first();

        // Prevent account enumeration and avoid issuing reset tokens for deactivated accounts.
        if (! $user || ! $user->is_active) {
            if ($user) {
                $this->auditService->logAuth('password_reset_blocked_inactive', $user, 'Reset requested for inactive account.');
            }

            return;
        }

        $this->auditService->logAuth('password_reset_request', $user);

        $status = Password::sendResetLink(['email' => $email]);

        if ($status === Password::RESET_THROTTLED) {
            throw new Exception(__($status), 429);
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

        if (! $user || ! $user->is_active) {
            throw new Exception('Unable to reset password for this account.', 400);
        }

        $status = Password::reset(
            ['email' => $email, 'token' => $token, 'password' => $password, 'password_confirmation' => $password],
            function ($user, $password) {
                $user->forceFill([
                    'password' => Hash::make($password),
                    'password_changed_at' => now(),
                    'must_change_password' => false,
                    'failed_login_attempts' => 0,
                    'locked_until' => null,
                ])->setRememberToken(Str::random(60));

                $user->save();
                $user->tokens()->delete();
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
