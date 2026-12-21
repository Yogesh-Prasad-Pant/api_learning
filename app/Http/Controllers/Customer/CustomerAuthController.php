<?php
namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\CartService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\RateLimiter;
use App\Notifications\CustomerPasswordResetCodeNotification;


class CustomerAuthController extends Controller
{
    public function register(Request $request, CartService $cartService): JsonResponse
    {
        $validated = $request->validate([
            'name'     => ['required', 'string', 'max:255'],
            'email'    => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
            'phone'    => ['nullable', 'string', 'max:20', 'unique:users,phone'],
        ]);
        $phone = $request->filled('phone') ? trim($request->phone) : null;
        $user = User::create([
            'name'     => $validated['name'],
            'email'    => $validated['email'],
            'password' => $validated['password'], // Auto-hashed via model cast
            'phone'    => $phone,
            'status'   => 'active',
        ]);

        $sessionId = $request->header('X-Session-ID') ?? $request->header('X-Guest-Token');
        if ($sessionId) {
            $cartService->mergeGuestCartToUser($sessionId, $user->id);
        }

        $token = $user->createToken('customer_auth_token')->plainTextToken;

        return response()->json([
            'success' => true,
            'message' => 'Account created successfully!',
            'token'   => $token,
            'user'    => $user->only(['id', 'name', 'email', 'phone']),
        ], 201);
    }
    public function login(Request $request, CartService $cartService): JsonResponse
    {
        // 1. Basic validation
       $validated = $request->validate([
            'login'    => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        $loginInput = trim($validated['login']);

        // 2. Identify credential format
        $isEmail = filter_var($loginInput, FILTER_VALIDATE_EMAIL) !== false;
        $isPhone = preg_match('/^\+?[0-9]{7,15}$/', $loginInput) === 1;

        if (! $isEmail && ! $isPhone) {
            throw ValidationException::withMessages([
                'login' => ['Please enter a valid email address or phone number.'],
            ]);
        }

        // 3. Query matching record directly
        $field = $isEmail ? 'email' : 'phone';
        $user  = User::where($field, $loginInput)->first();

        // 4. Verify credentials
        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            throw ValidationException::withMessages([
                'login' => ['Invalid credentials provided.'],
            ]);
        }

        // 5. Account status check (performed BEFORE merging cart)
        if ($user->status !== 'active') {
            return response()->json([
                'success' => false,
                'message' => 'Your account is ' . $user->status . '. Please contact support.',
            ], 403);
        }

        // Merge guest cart after confirming user status
        $sessionId = $request->header('X-Session-ID') ?? $request->header('X-Guest-Token');
        if ($sessionId) {
            $cartService->mergeGuestCartToUser($sessionId, $user->id);
        }

        // 6. Issue Sanctum token
        $token = $user->createToken('customer_auth_token')->plainTextToken;

        return response()->json([
            'success' => true,
            'message' => 'Logged in successfully!',
            'token'   => $token,
            'user'    => $user->only(['id', 'name', 'email', 'phone']),
        ]);
    }
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'success' => true,
            'message' => 'Logged out successfully.',
        ]);
    }
    
    public function forgotPassword(Request $request): JsonResponse
    {
        $request->validate([
            'email' => ['required', 'email'],
        ]);

        $email = strtolower(trim($request->email));

        $key = 'customer-password-reset-request:' . sha1(
            $email . '|' . $request->ip()
        );

        // Limit reset-code requests to three per 15 minutes.
        if (! RateLimiter::tooManyAttempts($key, 3)) {
            RateLimiter::hit($key, 900);

            $user = User::whereRaw('LOWER(email) = ?', [$email])->first();

            if ($user) {
                $resetToken = sprintf('%06d', random_int(1, 999999));

                DB::table('password_reset_tokens')->updateOrInsert(
                    ['email' => 'customer:' . $email],
                    [
                        'token' => Hash::make($resetToken),
                        'created_at' => now(),
                    ]
                );

                $user->notify(
                    new CustomerPasswordResetCodeNotification($resetToken)
                );
            }
        }

        // Same response regardless of whether the email exists.
        return response()->json([
            'success' => true,
            'message' => 'If an account exists with this email, a password reset code has been sent.',
        ]);
    }

    
    public function resetPassword(Request $request): JsonResponse
    {
        $request->validate([
            'email' => ['required', 'email'],
            'token' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $email = strtolower(trim($request->email));

        $key = 'password-reset:' . sha1($email . '|' . $request->ip());

        if (RateLimiter::tooManyAttempts($key, 5)) {
            return response()->json([
                'success' => false,
                'message' => 'Too many incorrect attempts. Please try again later.',
                'retry_after' => RateLimiter::availableIn($key),
            ], 429);
        }

        $tokenKey = 'customer:' . $email;

        $record = DB::table('password_reset_tokens')
            ->where('email', $tokenKey)
            ->first();

        if (! $record || ! Hash::check($request->token, $record->token)) {
            RateLimiter::hit($key, 900);

            return response()->json([
                'success' => false,
                'message' => 'Invalid or expired reset code.',
            ], 422);
        }

        if (now()->subMinutes(15)->greaterThan($record->created_at)) {
            DB::table('password_reset_tokens')
                ->where('email', $tokenKey)
                ->delete();

            RateLimiter::hit($key, 900);

            return response()->json([
                'success' => false,
                'message' => 'Invalid or expired reset code.',
            ], 422);
        }

        $user = User::whereRaw('LOWER(email) = ?', [$email])->first();

        if (! $user) {
            RateLimiter::hit($key, 900);

            return response()->json([
                'success' => false,
                'message' => 'Invalid or expired reset code.',
            ], 422);
        }

        DB::transaction(function () use ($user, $tokenKey) {
            $user->update([
                'password' => request()->password,
            ]);

            DB::table('password_reset_tokens')
                ->where('email', $tokenKey)
                ->delete();

            $user->tokens()->delete();
        });

        RateLimiter::clear($key);

        return response()->json([
            'success' => true,
            'message' => 'Password reset successfully! You can now log in.',
        ]);
    }

    public function changePassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'old_password' => ['required', 'string'],
            'new_password' => [
                'required',
                'string',
                'min:8',
                'confirmed',
                'different:old_password',
            ],
        ]);

        $user = $request->user();

        if (! Hash::check($validated['old_password'], $user->password)) {
            return response()->json([
                'success' => false,
                'message' => 'The current password is incorrect.',
            ], 422);
        }

        $user->password = $validated['new_password'];
        $user->save();

        $user->tokens()->delete();

        return response()->json([
            'success' => true,
            'message' => 'Password changed successfully.',
        ], 200);
    }
}