<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class CustomerController extends Controller
{
    /**
     * Return the authenticated customer's profile.
     */
    public function profile(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        return response()->json([
            'success' => true,
            'data' => $this->profileData($user),
        ]);
    }

    /**
     * Update the authenticated customer's profile.
     */
    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'phone' => [
                'sometimes',
                'nullable',
                'string',
                'max:20',
                Rule::unique('users', 'phone')->ignore($user->id),
            ],
            'city' => ['sometimes', 'nullable', 'string', 'max:100'],
            'address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'avatar' => [
                'sometimes',
                'nullable',
                'image',
                'mimes:jpeg,png,jpg,webp',
                'max:2048',
            ],
        ]);

        // Only allow the intended profile fields to be updated.
        $dataToUpdate = [];

        foreach (['name', 'phone', 'city', 'address'] as $field) {
            if (array_key_exists($field, $validated)) {
                $dataToUpdate[$field] = $validated[$field];
            }
        }

        $oldAvatarPath = $user->avatar;
        $newAvatarPath = null;

        if ($request->hasFile('avatar')) {
            $newAvatarPath = $request->file('avatar')->store(
                'avatars',
                'public'
            );

            if (! $newAvatarPath) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unable to upload the profile image.',
                ], 500);
            }

            $dataToUpdate['avatar'] = $newAvatarPath;
        }

        try {
            $user->fill($dataToUpdate);
            $user->save();
        } catch (\Throwable $exception) {
            // Clean up a newly uploaded file if the database update fails.
            if ($newAvatarPath) {
                Storage::disk('public')->delete($newAvatarPath);
            }

            throw $exception;
        }

        // Delete the old image only after the new image and profile are saved.
        if (
            $newAvatarPath &&
            $oldAvatarPath &&
            $oldAvatarPath !== $newAvatarPath
        ) {
            Storage::disk('public')->delete($oldAvatarPath);
        }

        $user->refresh();

        return response()->json([
            'success' => true,
            'message' => 'Profile updated successfully.',
            'data' => $this->profileData($user),
        ]);
    }

    /**
     * Deactivate the customer account and revoke all its API tokens.
     */
    public function deactivateAccount(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        $user->update([
            'status' => 'inactive',
        ]);

        // Revoke tokens from every device, not only the current device.
        $user->tokens()->delete();

        return response()->json([
            'success' => true,
            'message' => 'Account deactivated successfully. All sessions have been logged out.',
        ]);
    }

    /**
     * Build a safe and consistent customer profile response.
     */
    private function profileData(User $user): array
    {
        $user->load('defaultAddress');

        $defaultAddress = $user->defaultAddress;

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'avatar' => $user->avatar
                ? Storage::disk('public')->url($user->avatar)
                : null,
            'city' => $user->city,
            'address' => $user->address,
            'default_address' => $defaultAddress
                ? $defaultAddress->only([
                    'id',
                    'full_name',
                    'phone',
                    'address_line_1',
                    'address_line_2',
                    'city',
                    'state',
                    'postal_code',
                    'country',
                    'is_default',
                ])
                : null,
        ];
    }
}
