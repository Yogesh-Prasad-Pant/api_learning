<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Category;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use App\Http\Resources\CategoryResource;

class CategoryController extends Controller
{   
    public function index(Request $request)
    {
        $query = Category::with('parent', 'children');

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('name', 'LIKE', "%{$search}%")
                ->orWhere('slug', 'LIKE', "%{$search}%");
            });
        }

        if ($request->has('is_active')) {
            $query->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN));
        }

        if ($request->boolean('root_only')) {
            $query->whereNull('parent_id');
        }

        $categories = $query->orderBy('order_priority', 'asc')->latest()->paginate($request->input('per_page', 15));

        return response()->json([
            'success' => true, 
            'message' => 'Categories retrieved successfully.',
            'data'    => $categories,
        ], 200);
    }
    public function getCategories(Request $request)
    {
        $query = Category::where('is_active', true)->with('parent', 'activeChildren');

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('name', 'LIKE', "%{$search}%")
                ->orWhere('slug', 'LIKE', "%{$search}%");
            });
        }

        if ($request->boolean('root_only')) {
            $query->whereNull('parent_id');
        }

        $categories = $request->boolean('all')
            ? $query->orderBy('order_priority', 'asc')->latest()->get()
            : $query->orderBy('order_priority', 'asc')->latest()->paginate($request->input('per_page', 15));

        // CategoryResource strips out commission_rate, is_active, etc. for all categories & children
        return CategoryResource::collection($categories)->additional([
            'success' => true,
            'message' => 'Public categories retrieved successfully.',
        ]);
    }
    public function store(Request $request)
    {
        $validated = $this->validateCategory($request);

        // Upload media files using helper method
        $media = $this->handleMediaUploads($request, $validated);
        try {
            $category = new Category($validated);
            $this->assignGuardedFields($request, $category);
            $category->save();
        } catch (\Throwable $e) {
            foreach ($media['new'] as $file) {
                $this->deleteMediaFile($file);
            }

            throw $e;
        }
        return response()->json([
            'success' => true,
            'message' => 'Category created successfully.',
            'data'    => $category->load('parent')
        ], 201);
    }
    public function show(Category $category)
    {
        return response()->json([
            'success' => true,
            'data'    => $category->load(['parent', 'children'])
        ], 200);
    }
    public function update(Request $request, Category $category)
    {
        $validated = $this->validateCategory($request, $category->id);

        $media = $this->handleMediaUploads($request, $validated, $category);
        try {
            $category->fill($validated);
            $this->assignGuardedFields($request, $category);
            $category->save();
        } catch (\Throwable $e) {
            foreach ($media['new'] as $file) {
                $this->deleteMediaFile($file);
            }

            throw $e;
        }

        foreach ($media['old'] as $file) {
            $this->deleteMediaFile($file);
        }
        return response()->json([
            'success' => true,
            'message' => 'Category updated successfully.',
            'data'    => $category->load('parent')
        ], 200);
    }
    public function destroy(Category $category)
    {
        $hasChildren = Category::where('parent_id', $category->id)->exists();
        $hasProducts = \App\Models\Product::where('category_id', $category->id)->exists();
        if ($hasChildren || $hasProducts) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot delete a category that has child categories or products. Reassign them first.',
            ], 422);
        }
        // Delete all attached media files
        $this->deleteMediaFile($category->image);
        $this->deleteMediaFile($category->banner);

        $category->delete();

        return response()->json([
            'success' => true,
            'message' => 'Category deleted successfully.'
        ], 200);
    }
    private function validateCategory(Request $request, $id = null): array
    {
        $uniqueName = 'unique:categories,name' . ($id ? ",{$id}" : '');
        $uniqueSlug = 'unique:categories,slug' . ($id ? ",{$id}" : '');
        $nameRule   = $id ? 'sometimes|required' : 'required';

        $validated = $request->validate([
            'name'             => "{$nameRule}|string|max:255|{$uniqueName}",
            'slug'             => "nullable|string|max:255|{$uniqueSlug}",
            'parent_id'        => ['nullable', 'integer', Rule::exists('categories', 'id')
                                                        ->whereNull('deleted_at')
                                                        ->where('is_active', true), 
                                                        Rule::notIn([$id]),
                                    ],
            'image'            => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
            'banner'           => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
            'icon'             => 'nullable|string|max:255',
            'description'      => 'nullable|string',
            'meta_title'       => 'nullable|string|max:255',
            'meta_description' => 'nullable|string',
            'meta_keywords'    => 'nullable|string',
            'is_active'        => 'boolean',
            'is_featured'      => 'boolean',
            'is_menu'          => 'boolean',
            'order_priority'   => 'nullable|integer',
            'commission_rate'  => 'nullable|numeric|min:0|max:100',
            'attributes'       => 'nullable|array',
        ]);

        if (!empty($validated['parent_id']) && $id && $this->isDescendantCategory($id, (int) $validated['parent_id'])) 
        {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'parent_id' => ['A category cannot have one of its descendants as its parent.'],
            ]);
        }
        return $validated;
    }
    private function handleMediaUploads(Request $request, array &$validated, ?Category $category = null): array
    {
        $oldFiles = [];
        $newFiles = [];

        if ($request->hasFile('image')) {
            $newFiles['image'] = $request->file('image')->store('categories', 'public');

            if ($category && $category->image) {
                $oldFiles[] = $category->image;
            }

            $validated['image'] = $newFiles['image'];
        }

        if ($request->hasFile('banner')) {
            $newFiles['banner'] = $request->file('banner')->store('categories/banners', 'public');

            if ($category && $category->banner) {
                $oldFiles[] = $category->banner;
            }

            $validated['banner'] = $newFiles['banner'];
        }

        return [
            'old' => $oldFiles,
            'new' => $newFiles,
        ];
    }
    private function deleteMediaFile(?string $filePath): void
    {
        if ($filePath && Storage::disk('public')->exists($filePath)) {
            Storage::disk('public')->delete($filePath);
        }
    }
    private function assignGuardedFields(Request $request, Category $category): void
    {
        if ($request->has('is_active')) {
            $category->is_active = $request->boolean('is_active');
        }
        if ($request->has('is_featured')) {
            $category->is_featured = $request->boolean('is_featured');
        }
        if ($request->has('is_menu')) {
            $category->is_menu = $request->boolean('is_menu');
        }
        if ($request->has('commission_rate')) {
            $category->commission_rate = $request->input('commission_rate');
        }
    }
    private function isDescendantCategory(int $categoryId, int $candidateParentId): bool
    {
        $parentIds = [$categoryId];
        $visited = [];

        while (!empty($parentIds)) {
            $childIds = Category::whereIn('parent_id', $parentIds)
                ->pluck('id')
                ->all();

            $childIds = array_diff($childIds, $visited);

            if (in_array($candidateParentId, $childIds)) {
                return true;
            }

            $visited = array_merge($visited, $childIds);
            $parentIds = $childIds;
        }

        return false;
    }
}