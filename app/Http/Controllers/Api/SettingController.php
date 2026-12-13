<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SettingController extends Controller
{
    public function __construct(protected AuditService $auditService) {}

    public function index(Request $request): JsonResponse
    {
        if (! $request->user()->isSuperAdmin() && ! $request->user()->hasAnyPermission(['settings.view', 'settings.manage'])) {
            abort(403);
        }

        $settings = Setting::all()->map(function (Setting $setting) {
            $arr = $setting->toArray();
            if ($this->isSensitiveKey((string) $setting->key)) {
                $arr['value'] = ($setting->value !== null && $setting->value !== '') ? '********' : '';
            }

            return $arr;
        });

        return response()->json(['data' => $settings]);
    }

    public function update(Request $request): JsonResponse
    {
        if (! $request->user()->isSuperAdmin() && ! $request->user()->hasPermission('settings.manage')) {
            abort(403);
        }

        $validated = $request->validate([
            'settings' => 'required|array',
            'settings.*.id' => 'required|exists:settings,id',
            'settings.*.value' => 'nullable|string',
        ]);

        $errors = [];
        $settingsToUpdate = [];
        $settingsById = Setting::whereIn('id', collect($validated['settings'])->pluck('id')->unique()->all())
            ->get()
            ->keyBy('id');

        foreach ($validated['settings'] as $index => $item) {
            $setting = $settingsById->get($item['id']);
            if (! $setting) {
                continue;
            }

            $val = $item['value'];

            // Skip masked placeholders for sensitive settings
            if ($this->isSensitiveKey((string) $setting->key) && $val === '********') {
                continue;
            }

            if ($setting->type === 'integer' && $val !== null && $val !== '') {
                if (filter_var($val, FILTER_VALIDATE_INT) === false) {
                    $errors["settings.{$index}.value"] = ["{$setting->key} must be a valid integer."];

                    continue;
                }

                $intVal = (int) $val;
                if ($setting->key === 'min_attendance_percentage' && ($intVal < 0 || $intVal > 100)) {
                    $errors["settings.{$index}.value"] = ['Attendance percentage must be between 0 and 100.'];

                    continue;
                }
                if ($setting->key === 'attendance_edit_window_hours' && ($intVal < 0 || $intVal > 720)) {
                    $errors["settings.{$index}.value"] = ['Attendance edit window must be between 0 and 720 hours.'];

                    continue;
                }
                if ($setting->key === 'password_min_length' && $intVal < 6) {
                    $errors["settings.{$index}.value"] = ['Password minimum length must be at least 6 characters.'];

                    continue;
                }
                if ($setting->key === 'max_login_attempts' && ($intVal < 1 || $intVal > 50)) {
                    $errors["settings.{$index}.value"] = ['Max login attempts must be between 1 and 50.'];

                    continue;
                }
            }

            if ($setting->type === 'boolean' && $val !== null && $val !== '') {
                $lower = strtolower(trim($val));
                if (! in_array($lower, ['true', 'false', '1', '0'], true)) {
                    $errors["settings.{$index}.value"] = ["{$setting->key} must be true or false."];

                    continue;
                }
                $val = in_array($lower, ['true', '1'], true) ? 'true' : 'false';
            }

            if ($setting->key === 'sms_driver' && $val !== null && $val !== '') {
                if (! in_array(strtolower(trim($val)), ['log', 'webhook'], true)) {
                    $errors["settings.{$index}.value"] = ['SMS driver must be log or webhook.'];

                    continue;
                }
                $val = strtolower(trim($val));
            }

            if ($setting->key === 'institution_email' && $val !== null && $val !== '') {
                if (! filter_var($val, FILTER_VALIDATE_EMAIL)) {
                    $errors["settings.{$index}.value"] = ['Institution email must be a valid email address.'];

                    continue;
                }
            }

            $settingsToUpdate[] = [$setting, $val];
        }

        if (! empty($errors)) {
            return response()->json([
                'message' => 'The given data was invalid.',
                'errors' => $errors,
            ], 422);
        }

        DB::transaction(function () use ($settingsToUpdate) {
            $changedOld = [];
            $changedNew = [];
            foreach ($settingsToUpdate as [$setting, $val]) {
                if ((string) $setting->value !== (string) $val) {
                    $changedOld[$setting->key] = $setting->value;
                    $changedNew[$setting->key] = $val;
                    $setting->update(['value' => $val]);
                }
            }

            if ($changedNew !== []) {
                $this->auditService->log(
                    'settings_updated',
                    $settingsToUpdate[0][0],
                    $changedOld,
                    $changedNew,
                    sprintf('Updated %d institutional setting(s): %s', count($changedNew), implode(', ', array_keys($changedNew)))
                );
            }
        });

        return response()->json(['message' => 'Settings updated successfully']);
    }

    protected function isSensitiveKey(string $key): bool
    {
        $lower = strtolower($key);
        $safePolicyKeys = [
            'password_min_length',
            'password_expiry_days',
            'password_history_count',
        ];
        if (in_array($lower, $safePolicyKeys, true)) {
            return false;
        }

        return str_contains($lower, 'password')
            || str_contains($lower, 'secret')
            || str_contains($lower, 'token')
            || str_contains($lower, 'api_key')
            || str_contains($lower, 'passkey');
    }
}
