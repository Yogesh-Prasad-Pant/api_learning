<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;


class AssignShopContext
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {   
        $shopId = $request->header('X-Shop-Id');
        if(!$shopId) {
            return response()->json([
                'status' => 'error',
                'message' => 'Missing shop context. Please select a shop first.'
            ],422);
        }
        $admin = $request->user('admin');
        if (!$admin) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthenticated.'
            ], 401);
        }

        $shop = $admin->shops()->find($shopId);
            if(!$shop){
                return response()->json([
                    'status' => 'error',
                    'message' => 'Unauthorized access request to this shop environment.'
                ], 403);
            }
        $request->merge(['active_shop' => $shop]);
        return $next($request);
    }
}
