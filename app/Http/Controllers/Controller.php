<?php

namespace App\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;

abstract class Controller
{
    use AuthorizesRequests;

    /**
     * Normalize string query-parameter booleans ('true'/'false') before Laravel boolean validation.
     *
     * @param  array<int, string>  $keys
     */
    protected function normalizeBooleanQueryParams(Request $request, array $keys): void
    {
        $updates = [];

        foreach ($keys as $key) {
            if (! $request->exists($key)) {
                continue;
            }

            $value = $request->input($key);
            if ($value === '' || $value === null || ! is_string($value)) {
                continue;
            }

            $lower = strtolower(trim($value));
            if ($lower === 'true') {
                $updates[$key] = '1';
            } elseif ($lower === 'false') {
                $updates[$key] = '0';
            }
        }

        if ($updates !== []) {
            $request->merge($updates);
        }
    }
}
