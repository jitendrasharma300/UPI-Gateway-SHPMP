<?php

namespace App\Support;

use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class BrowserReturn
{
    // Only navigate to an existing, same-origin GET page after a POST.
    public static function afterAuth(Request $request)
    {
        $target = $request->session()->pull('url.intended');
        $fallback = route('dashboard', absolute: false);
        $path = self::page($request, $target) ?? $fallback;

        return redirect()->away($path, 303);
    }

    private static function page(Request $request, mixed $target): ?string
    {
        if (!is_string($target) || !str_starts_with($target, $request->getSchemeAndHttpHost().'/')) {
            return null;
        }
        $path = substr($target, strlen($request->getSchemeAndHttpHost()));
        if (preg_match('/[\x00-\x20\x7f\\\\]/', $path) || str_starts_with(rawurldecode($path), '//')) {
            return null;
        }
        $base = $request->getBasePath();
        if ($base !== '' && !str_starts_with($path, $base.'/')) {
            return null;
        }
        try {
            $probe = Request::create($request->getSchemeAndHttpHost().substr($path, strlen($base)), 'GET');
            $route = app('router')->getRoutes()->match($probe);
        } catch (HttpExceptionInterface|\InvalidArgumentException) {
            return null;
        }
        if (!$route->named('dashboard', 'orders.*', 'accounts.*', 'settings', 'settings.*', 'billing.*', 'subscription', 'admin.*')) {
            return null;
        }

        return $path;
    }
}
