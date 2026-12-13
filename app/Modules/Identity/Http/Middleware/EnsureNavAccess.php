<?php

namespace App\Modules\Identity\Http\Middleware;

use App\Modules\Identity\Support\AccessRegistry;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureNavAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || $user->isOwner()) return $next($request);

        $routeName = (string) $request->route()?->getName();
        if ($routeName === '') return $next($request);

        $required = AccessRegistry::permissionForRoute($routeName);
        if (! $required) return $next($request);

        // Strict: require mapped nav permission, or an implied business permission for it.
        // This preserves access for legacy/business-perm users without reopening the old
        // "no nav.* assigned => allow every nav route" bypass.
        if ($user->hasPermission($required)) return $next($request);
        foreach (AccessRegistry::impliedPermissions($required) as $implied) {
            if ($user->hasPermission($implied)) return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'ليس لديك صلاحية للوصول لهذه الصفحة.'], 403);
        }
        abort(403, 'ليس لديك صلاحية للوصول لهذه الصفحة.');
    }
}
