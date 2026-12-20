<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Admin;
use App\Notifications\AdminResetPasswordNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;



class PasswordResetController extends Controller
{
// send reset link     
    
    
    public function sendResetLink(Request $request){
        $request->validate([
            'email' => ['required', 'email'],
        ]);

        $email = strtolower(trim($request->email));

        $key = 'admin-password-reset-request:' . sha1(
            $email . '|' . $request->ip()
        );

        if (! RateLimiter::tooManyAttempts($key, 3)) {
            RateLimiter::hit($key, 900);

            $admin = Admin::whereRaw('LOWER(email) = ?', [$email])->first();

            if ($admin) {
                $token = Str::random(60);

                DB::table('password_reset_tokens')->updateOrInsert(
                    ['email' => 'admin:' . $email],
                    [
                        'token' => hash('sha256', $token),
                        'created_at' => now(),
                    ]
                );

                $admin->notify(
                    new AdminResetPasswordNotification($token)
                );
            }
        }

        return response()->json([
            'message' => 'If an admin account exists with this email, a password reset link has been sent.',
        ]);
    }



// reset password
        
    
    public function resetPassword(Request $request)
    {
        $request->validate([
            'email' => ['required', 'email'],
            'token' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $email = strtolower(trim($request->email));

        $key = 'admin-password-reset:' . sha1(
            $email . '|' . $request->ip()
        );

        if (RateLimiter::tooManyAttempts($key, 5)) {
            return response()->json([
                'message' => 'Too many incorrect attempts. Please try again later.',
                'retry_after' => RateLimiter::availableIn($key),
            ], 429);
        }

        $tokenKey = 'admin:' . $email;

        $resetData = DB::table('password_reset_tokens')
            ->where('email', $tokenKey)
            ->first();

        if (! $resetData || ! hash_equals(
            $resetData->token,
            hash('sha256', $request->token)
        )) {
            RateLimiter::hit($key, 900);

            return response()->json([
                'message' => 'Invalid token or email.',
            ], 400);
        }

        if (Carbon::parse($resetData->created_at)->addMinutes(60)->isPast()) {
            DB::table('password_reset_tokens')
                ->where('email', $tokenKey)
                ->delete();

            RateLimiter::hit($key, 900);

            return response()->json([
                'message' => 'Invalid token or email.',
            ], 400);
        }

        $admin = Admin::whereRaw('LOWER(email) = ?', [$email])->first();

        if (! $admin) {
            RateLimiter::hit($key, 900);

            return response()->json([
                'message' => 'Invalid token or email.',
            ], 400);
        }

        DB::transaction(function () use ($admin, $tokenKey) {
            $admin->password = request()->password;
            $admin->save();

            $admin->tokens()->delete();

            DB::table('password_reset_tokens')
                ->where('email', $tokenKey)
                ->delete();
        });

        RateLimiter::clear($key);

        return response()->json([
            'message' => 'Password reset successfully!',
        ]);
    }


}
