<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class BrandController extends Controller
{
    /**
     * Display all brands for Super Admin.
     */
    public function index(Request $request)
    {
        $query = Brand::query()->withCount('products');

        // Search by name or slug.
        if ($request->filled('search')) {
            $search = $request->input('search');

            $query->where(function ($q) use ($search) {
                $q->where('name', 'LIKE', "%{$search}%")
                    ->orWhere('slug', 'LIKE', "%{$search}%");
            });
        }

        // Filter by active status.
        if ($request->has('is_active')) {
            $query->where(
                'is_active',
                filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN)
            );
        }

        // Filter featured brands.
        if ($request->has('is_featured')) {
            $query->where(
                'is_featured',
                filter_var($request->input('is_featured'), FILTER_VALIDATE_BOOLEAN)
            );
        }

        $brands = $query
            ->orderBy('order_priority')
            ->latest()
            ->paginate(min((int) $request->input('per_page', 15), 100));

        return response()->json([
            'success' => true,
            'message' => 'Brands retrieved successfully.',
            'data' => $brands,
        ], 200);
    }

    /**
     * Create a new brand.
     */
    public function store(Request $request)
    {
        // Generate slug automatically if not provided.
        if (!$request->filled('slug') && $request->filled('name')) {
            $request->merge([
                'slug' => Str::slug($request->input('name')),
            ]);
        }

        $validated = $this->validateBrand($request);

        $media = [];

        try {
            $media = $this->handleMediaUploads($request);

            $brand = new Brand($validated);

            // Assign uploaded media paths.
            $brand->logo = $media['logo'] ?? null;
            $brand->banner = $media['banner'] ?? null;

            $brand->save();

        } catch (\Throwable $e) {
            $this->deleteMediaFiles(array_values($media));

            throw $e;
        }

        return response()->json([
            'success' => true,
            'message' => 'Brand created successfully.',
            'data' => $brand,
        ], 201);
    }

    /**
     * Display a single brand.
     */
    public function show(Brand $brand)
    {
        $brand->loadCount('products');

        return response()->json([
            'success' => true,
            'message' => 'Brand retrieved successfully.',
            'data' => $brand,
        ], 200);
    }

    /**
     * Update an existing brand.
     */
    public function update(Request $request, Brand $brand)
    {
        // Regenerate slug when name changes and no slug is supplied.
        if (
            !$request->filled('slug') &&
            $request->filled('name') &&
            $request->input('name') !== $brand->name
        ) {
            $request->merge([
                'slug' => Str::slug($request->input('name')),
            ]);
        }

        $validated = $this->validateBrand($request, $brand->id);

        $oldMedia = [];
        $newMedia = [];

        try {
            $newMedia = $this->handleMediaUploads($request);

            $brand->fill($validated);

            if (isset($newMedia['logo'])) {
                $oldMedia[] = $brand->logo;
                $brand->logo = $newMedia['logo'];
            }

            if (isset($newMedia['banner'])) {
                $oldMedia[] = $brand->banner;
                $brand->banner = $newMedia['banner'];
            }

            $brand->save();

        } catch (\Throwable $e) {
            $this->deleteMediaFiles(array_values($newMedia));

            throw $e;
        }

        // Delete old images only after successful database update.
        $this->deleteMediaFiles($oldMedia);

        return response()->json([
            'success' => true,
            'message' => 'Brand updated successfully.',
            'data' => $brand->fresh()->loadCount('products'),
        ], 200);
    }

    /**
     * Soft-delete a brand.
     */
    public function destroy(Brand $brand)
    {
        // Preserve brand references used by global products.
        $hasProducts = DB::table('products')
            ->where('brand_id', $brand->id)
            ->exists();

        if ($hasProducts) {
            return response()->json([
                'success' => false,
                'message' => 'This brand is already associated with products. Deactivate it instead of deleting it.',
            ], 422);
        }

        $logo = $brand->logo;
        $banner = $brand->banner;

        $brand->delete();

        // Remove media only after successful soft deletion.
        $this->deleteMediaFiles([$logo, $banner]);

        return response()->json([
            'success' => true,
            'message' => 'Brand deleted successfully.',
        ], 200);
    }

    /**
     * Validate brand information.
     */
    private function validateBrand(Request $request, ?int $id = null): array
    {
        return $request->validate([
            'name' => [
                $id ? 'sometimes' : 'required',
                'string',
                'max:255',
                Rule::unique('brands', 'name')->ignore($id),
            ],

            'slug' => [
                $id ? 'sometimes' : 'required',
                'string',
                'max:255',
                Rule::unique('brands', 'slug')->ignore($id),
            ],

            'logo' => [
                'nullable',
                'image',
                'mimes:jpeg,png,jpg,webp',
                'max:2048',
            ],

            'banner' => [
                'nullable',
                'image',
                'mimes:jpeg,png,jpg,webp',
                'max:4096',
            ],

            'is_active' => [
                'sometimes',
                'boolean',
            ],

            'is_featured' => [
                'sometimes',
                'boolean',
            ],

            'order_priority' => [
                'sometimes',
                'integer',
                'min:0',
            ],

            'website_url' => [
                'nullable',
                'url',
                'max:255',
            ],

            'meta_title' => [
                'nullable',
                'string',
                'max:255',
            ],

            'meta_description' => [
                'nullable',
                'string',
            ],

            'meta_keywords' => [
                'nullable',
                'string',
            ],
        ]);
    }

    /**
     * Upload brand logo and banner.
     */
    private function handleMediaUploads(Request $request): array
    {
        $uploaded = [];

        try {
            if ($request->hasFile('logo')) {
                $uploaded['logo'] = $request->file('logo')
                    ->store('brands/logos', 'public');
            }

            if ($request->hasFile('banner')) {
                $uploaded['banner'] = $request->file('banner')
                    ->store('brands/banners', 'public');
            }

            return $uploaded;

        } catch (\Throwable $e) {
            $this->deleteMediaFiles(array_values($uploaded));

            throw $e;
        }
    }

    /**
     * Delete uploaded media files.
     */
    private function deleteMediaFiles(array $files): void
    {
        foreach ($files as $file) {
            if (
                $file &&
                Storage::disk('public')->exists($file)
            ) {
                Storage::disk('public')->delete($file);
            }
        }
    }
}
