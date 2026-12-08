<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use Illuminate\Http\Request;

class BrandController extends Controller
{
    /**
     * Return active brands for the public marketplace.
     */
    public function index(Request $request)
    {
        $query = Brand::query()
            ->where('is_active', true)
            ->select([
                'id',
                'name',
                'slug',
                'logo',
                'banner',
                'is_featured',
                'order_priority',
                'website_url',
            ]);

        if ($request->filled('search')) {
            $search = $request->input('search');

            $query->where(function ($q) use ($search) {
                $q->where('name', 'LIKE', "%{$search}%")
                    ->orWhere('slug', 'LIKE', "%{$search}%");
            });
        }

        if ($request->boolean('featured')) {
            $query->where('is_featured', true);
        }

        $brands = $query
            ->orderBy('order_priority')
            ->orderBy('name')
            ->paginate(min((int) $request->input('per_page', 20), 100));

        return response()->json([
            'success' => true,
            'message' => 'Active brands retrieved successfully.',
            'data' => $brands,
        ], 200);
    }

    /**
     * Return one active brand by slug.
     */
    public function show(string $slug)
    {
        $brand = Brand::query()
            ->where('slug', $slug)
            ->where('is_active', true)
            ->first();

        if (!$brand) {
            return response()->json([
                'success' => false,
                'message' => 'Brand not found.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Brand retrieved successfully.',
            'data' => $brand,
        ], 200);
    }
}
