<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Models\CustomerAddress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CustomerAddressController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $addresses = $request->user()
            ->addresses()
            ->latest()
            ->get();

        return response()->json([
            'status' => true,
            'message' => $addresses->isEmpty()
                ? 'No addresses found.'
                : 'Addresses retrieved successfully.',
            'data' => $addresses,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'full_name' => 'required|string|max:255',
            'phone' => 'required|string|max:20',
            'address_line_1' => 'required|string|max:255',
            'address_line_2' => 'nullable|string|max:255',
            'city' => 'required|string|max:100',
            'state' => 'nullable|string|max:100',
            'postal_code' => 'nullable|string|max:20',
            'country' => 'nullable|string|max:100',
            'is_default' => 'nullable|boolean',
        ]);

        $user = $request->user();

        $address = DB::transaction(function () use ($user, $validated) {
            // Lock the customer row to serialize default-address changes.
            $user->newQuery()
                ->whereKey($user->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $isFirstAddress = !$user->addresses()->exists();

            $shouldBeDefault = $isFirstAddress
                || ($validated['is_default'] ?? false);

            if ($shouldBeDefault) {
                $user->addresses()->update([
                    'is_default' => false,
                ]);
            }

            $validated['is_default'] = $shouldBeDefault;

            return $user->addresses()->create($validated);
        });

        return response()->json([
            'status' => true,
            'message' => 'Address created successfully.',
            'data' => $address,
        ], 201);
    }

    public function show(
        Request $request,
        CustomerAddress $customerAddress
    ): JsonResponse {
        $address = $this->getOwnedAddress($request, $customerAddress);

        if (!$address) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthorized action.',
            ], 403);
        }

        return response()->json([
            'status' => true,
            'data' => $address,
        ]);
    }

    public function update(
        Request $request,
        CustomerAddress $customerAddress
    ): JsonResponse {
        $address = $this->getOwnedAddress($request, $customerAddress);

        if (!$address) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthorized action.',
            ], 403);
        }

        $validated = $request->validate([
            'full_name' => 'sometimes|required|string|max:255',
            'phone' => 'sometimes|required|string|max:20',
            'address_line_1' => 'sometimes|required|string|max:255',
            'address_line_2' => 'nullable|string|max:255',
            'city' => 'sometimes|required|string|max:100',
            'state' => 'nullable|string|max:100',
            'postal_code' => 'nullable|string|max:20',
            'country' => 'nullable|string|max:100',
            'is_default' => 'sometimes|boolean',
        ]);

        DB::transaction(function () use (
            $request,
            $address,
            $validated
        ) {
            if (($validated['is_default'] ?? false) === true) {
                $request->user()->addresses()->update([
                    'is_default' => false,
                ]);
            }

            $address->update($validated);
        });

        return response()->json([
            'status' => true,
            'message' => 'Address updated successfully.',
            'data' => $address->fresh(),
        ]);
    }

    public function setDefault(
        Request $request,
        CustomerAddress $customerAddress
    ): JsonResponse {
        $address = $this->getOwnedAddress($request, $customerAddress);

        if (!$address) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthorized action.',
            ], 403);
        }

        DB::transaction(function () use ($request, $address) {
            $request->user()->newQuery()
                ->whereKey($request->user()->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $request->user()->addresses()->update([
                'is_default' => false,
            ]);

            $address->update([
                'is_default' => true,
            ]);
        });

        return response()->json([
            'status' => true,
            'message' => 'Default address set successfully.',
        ]);
    }

    public function destroy(
        Request $request,
        CustomerAddress $customerAddress
    ): JsonResponse {
        $address = $this->getOwnedAddress($request, $customerAddress);

        if (!$address) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthorized action.',
            ], 403);
        }

        DB::transaction(function () use ($request, $address) {
            $request->user()->newQuery()
                ->whereKey($request->user()->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $wasDefault = $address->is_default;

            $address->delete();

            if ($wasDefault) {
                $nextAddress = $request->user()
                    ->addresses()
                    ->orderBy('id')
                    ->first();

                if ($nextAddress) {
                    $nextAddress->update([
                        'is_default' => true,
                    ]);
                }
            }
        });

        return response()->json([
            'status' => true,
            'message' => 'Address deleted successfully.',
        ]);
    }

    private function getOwnedAddress(
        Request $request,
        CustomerAddress $customerAddress
    ): ?CustomerAddress {
        return $request->user()
            ->addresses()
            ->whereKey($customerAddress->getKey())
            ->first();
    }
}
