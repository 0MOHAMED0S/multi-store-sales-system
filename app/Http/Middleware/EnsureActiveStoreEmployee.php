<?php

namespace App\Http\Middleware;

use App\Exceptions\StoreAccessException;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveStoreEmployee
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || ! $user->is_active || $user->store_id === null) {
            throw new StoreAccessException('Employee account is inactive or not assigned to any store.');
        }

        $user->loadMissing('store');

        if ($user->store === null || ! $user->store->is_active) {
            throw new StoreAccessException('Assigned store is missing or inactive.');
        }

        return $next($request);
    }
}
