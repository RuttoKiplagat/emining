<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Collection;

class SettingService
{
    /**
     * Get a setting by key.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $setting = Setting::where('key', $key)->first();
        return $setting ? $setting->value : $default;
    }

    /**
     * Set a setting.
     */
    public function set(string $key, mixed $value, string $group = 'general'): Setting
    {
        return Setting::updateOrCreate(
            ['key' => $key],
            ['value' => $value, 'group' => $group]
        );
    }

    /**
     * Get all settings for a specific group.
     */
    public function getGroup(string $group): Collection
    {
        return Setting::where('group', $group)->get();
    }

    /**
     * Get all public settings.
     */
    public function getPublic(): Collection
    {
        return Setting::where('is_public', true)->get();
    }

    /**
     * Get all settings grouped by their group name.
     */
    public function getAllGrouped(): array
    {
        return Setting::all()->groupBy('group')->toArray();
    }
}
