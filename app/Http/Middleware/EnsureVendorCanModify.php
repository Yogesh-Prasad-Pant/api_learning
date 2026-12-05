<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureVendorCanModify
{
    public function handle(Request $request, Closure $next): Response
    {
        $admin = $request->user('admin');

        // Authentication middleware handles unauthenticated requests.
        if (!$admin) {
            return $next($request);
        }

        // Vendors must always be able to log out.
        $isLogout = $request->route()?->getActionMethod() === 'logout';

        // Allow read-only HTTP methods, except the shop status toggle.
        $isReadOnly = in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)
            && $request->route()?->getActionMethod() !== 'toggleShopStatus';

        if ($admin->status === 'active' || $isLogout || $isReadOnly) {
            return $next($request);
        }

        return response()->json([
            'status' => 'error',
            'message' => $admin->status === 'suspended'
                ? 'Your account is suspended. You can only view information.'
                : 'Your account is pending. You can only view information.',
        ], 403);
    }
}
