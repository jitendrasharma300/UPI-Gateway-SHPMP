<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Http\Request;

final class ConfirmAdminAction extends RequirePassword
{
    public function handle($request, Closure $next, $redirectToRoute = null, $passwordTimeoutSeconds = null)
    {
        if ($request->isMethod('GET') || $request->expectsJson()
            || !$this->shouldConfirmPassword($request, $passwordTimeoutSeconds)) {
            return parent::handle($request, $next, $redirectToRoute, $passwordTimeoutSeconds);
        }

        // Never replay a write, and never store card, password or form data.
        $session = $request->session();
        $session->put('url.intended', $session->previousUrl() ?: route('dashboard'));
        $session->put('admin.action_interrupted', true);
        return redirect()->away(route('password.confirm', absolute: false), 303);
    }
}
