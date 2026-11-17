<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use Illuminate\Http\Request;

class SettingController extends Controller
{
    public function index(Request $request)
    {
        if (!$request->user()->hasAnyPermission(['settings.view', 'settings.manage'])) {
            abort(403);
        }

        return response()->json(['data' => Setting::all()]);
    }

    public function update(Request $request)
    {
        if (!$request->user()->hasPermission('settings.manage')) {
            abort(403);
        }

        $validated = $request->validate([
            'settings' => 'required|array',
            'settings.*.id' => 'required|exists:settings,id',
            'settings.*.value' => 'nullable|string'
        ]);

        $errors = [];
        $settingsToUpdate = [];

        foreach ($validated['settings'] as $index => $item) {
            $setting = Setting::find($item['id']);
            if (!$setting) continue;

            $val = $item['value'];

            if ($setting->type === 'integer' && $val !== null && $val !== '') {
                if (!ctype_digit(ltrim(strval($val), '-')) && !is_int($val)) {
                    $errors["settings.{$index}.value"] = ["{$setting->key} must be a valid integer."];
                    continue;
                }

                $intVal = (int) $val;
                if ($setting->key === 'min_attendance_percentage' && ($intVal < 0 || $intVal > 100)) {
                    $errors["settings.{$index}.value"] = ["Attendance percentage must be between 0 and 100."];
                    continue;
                }
                if ($setting->key === 'password_min_length' && $intVal < 6) {
                    $errors["settings.{$index}.value"] = ["Password minimum length must be at least 6 characters."];
                    continue;
                }
                if ($setting->key === 'max_login_attempts' && ($intVal < 1 || $intVal > 50)) {
                    $errors["settings.{$index}.value"] = ["Max login attempts must be between 1 and 50."];
                    continue;
                }
            }

            if ($setting->key === 'institution_email' && $val !== null && $val !== '') {
                if (!filter_var($val, FILTER_VALIDATE_EMAIL)) {
                    $errors["settings.{$index}.value"] = ["Institution email must be a valid email address."];
                    continue;
                }
            }

            $settingsToUpdate[] = [$setting, $val];
        }

        if (!empty($errors)) {
            return response()->json([
                'message' => 'The given data was invalid.',
                'errors' => $errors
            ], 422);
        }

        foreach ($settingsToUpdate as [$setting, $val]) {
            $setting->update(['value' => $val]);
        }

        return response()->json(['message' => 'Settings updated successfully']);
    }
}
