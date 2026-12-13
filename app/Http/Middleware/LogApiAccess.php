<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class LogApiAccess
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()) {
            $query = $request->query();
            foreach (array_keys($query) as $key) {
                $lower = strtolower((string) $key);
                if (str_contains($lower, 'token') || str_contains($lower, 'password') || str_contains($lower, 'secret') || str_contains($lower, 'key')) {
                    $query[$key] = '********';
                }
            }
            $sanitizedUrl = $request->url().(! empty($query) ? '?'.http_build_query($query) : '');

            Log::info('API Access Log', [
                'user_id' => $request->user()->id,
                'method' => $request->method(),
                'url' => $sanitizedUrl,
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        }

        return $next($request);
    }
}
