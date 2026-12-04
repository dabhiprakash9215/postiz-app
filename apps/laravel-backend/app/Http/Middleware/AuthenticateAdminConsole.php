<?php

namespace App\Http\Middleware;

use App\Auth\AdminConsoleSessions;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateAdminConsole
{
    public function __construct(private AdminConsoleSessions $sessions) {}

    public function handle(Request $request, Closure $next, ?string $role = null): Response
    {
        $user = $this->sessions->resolve($request);
        abort_unless($user, 401, 'Your admin session has expired.');
        abort_if($role === 'super' && ! $user->is_super_admin, 403, 'Super-admin access is required.');
        $request->setUserResolver(static fn () => $user);

        return $next($request);
    }
}
