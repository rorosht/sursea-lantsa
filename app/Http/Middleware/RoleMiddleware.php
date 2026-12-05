<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Controller;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RoleMiddleware
{
    public function handle(Request $request, Closure $next, string $requiredRole): Response
    {
        // Always reload the account from the database so changes made by the admin
        // (deleted account, rejected/suspended operator) take effect immediately.
        $loggedInUser = Controller::currentUser();

        $operatorNoLongerApproved = $loggedInUser
            && $loggedInUser->role === 'operator'
            && ! ($loggedInUser->approved && $loggedInUser->application_status === 'Approved');

        if (! $loggedInUser || $operatorNoLongerApproved || ! $loggedInUser->hasRoleAbility($loggedInUser->role)) {
            Controller::clearPortalSession($request);

            if ($request->expectsJson()) {
                return response()->json(['message' => 'Unauthenticated or missing Sanctum role ability.'], 401);
            }

            return redirect()->guest(route('login'));
        }

        $existingSessionUser = $request->session()->get('user', []);
        $refreshedUser = Controller::userToArray($loggedInUser);

        if (is_array($existingSessionUser)) {
            foreach (['sanctum_token', 'sanctum_token_id', 'sanctum_abilities'] as $tokenKey) {
                if (empty($refreshedUser[$tokenKey]) && ! empty($existingSessionUser[$tokenKey])) {
                    $refreshedUser[$tokenKey] = $existingSessionUser[$tokenKey];
                }
            }
        }

        if (empty($refreshedUser['sanctum_token_id']) && $loggedInUser->currentAccessToken()?->id) {
            $refreshedUser['sanctum_token_id'] = $loggedInUser->currentAccessToken()->id;
        }
        if (empty($refreshedUser['sanctum_abilities'])) {
            $refreshedUser['sanctum_abilities'] = $loggedInUser->sanctumAbilities();
        }

        // Keep the session copy up to date for the views.
        $request->session()->put('user', $refreshedUser);

        if ($loggedInUser->role !== $requiredRole || ! $loggedInUser->hasRoleAbility($requiredRole)) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Forbidden: insufficient role ability.'], 403);
            }

            return redirect(Controller::homeFor($loggedInUser->role));
        }

        return $next($request);
    }
}
