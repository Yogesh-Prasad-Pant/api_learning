<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\CategoryRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CategoryRequestController extends Controller
{
    // SHOP ADMIN METHODS 
    public function store(Request $request){
        $validated = $request->validate([
            'name'                => ['required', 'string', 'max:255'],
            'reason'              => ['nullable', 'string', 'max:1000'],
            'suggested_parent_id' => ['nullable', 'integer',
                                        Rule::exists('categories', 'id')
                                            ->whereNull('deleted_at')
                                            ->where('is_active', true),
                                     ],
        ]);

        $shop = $request->active_shop;
        $shopId = $shop ? $shop->id : null;
        $admin = auth('admin')->user();

        $categoryRequest = new CategoryRequest();
        $categoryRequest->fill($validated);
        $categoryRequest->admin_id = $admin->id;
        $categoryRequest->shop_id  = $shopId;
        $categoryRequest->status   = 'pending';
        $categoryRequest->save();

        return response()->json([
            'message' => 'Category request submitted successfully and is pending Superadmin review.',
            'data'    => $categoryRequest->load('suggestedParent:id,name'),
        ], 201);
    }

    public function myShopRequest(Request $request){
        $shop = $request->active_shop;
        $shopId = $shop ? $shop->id : null;
        $admin = auth('admin')->user();

        $requests = CategoryRequest::with('suggestedParent:id,name')
            ->where('shop_id', $shopId)
            ->where('admin_id', $admin->id)
            ->latest()
            ->paginate($request->get('per_page', 15));

        return response()->json([
            'status' => 'success',
            'data'   => $requests,
        ]);
    }

    public function update(Request $request, $id){
        $shop = $request->active_shop;
        $shopId = $shop ? $shop->id : null;
        $admin = auth('admin')->user();

        $categoryRequest = CategoryRequest::where('id', $id)
            ->where('shop_id', $shopId)
            ->where('admin_id', $admin->id)
            ->firstOrFail();

        if ($categoryRequest->status !== 'pending') {
            return response()->json([
                'message' => 'Cannot update a request that has already been processed.'
            ], 422);
        }

        $validated = $request->validate([
            'name'                => ['required', 'string', 'max:255'],
            'reason'              => ['nullable', 'string', 'max:1000'],
            'suggested_parent_id' => ['nullable', 'integer',
                                        Rule::exists('categories', 'id')
                                            ->whereNull('deleted_at')
                                            ->where('is_active', true),
                                     ],
        ]);

        $categoryRequest->update($validated);

        return response()->json([
            'message' => 'Category request updated successfully.',
            'data'    => $categoryRequest->load('suggestedParent:id,name'),
        ]);
    }

    public function destroy(Request $request, $id){
        $shop = $request->active_shop;
        $shopId = $shop ? $shop->id : null;
        $admin = auth('admin')->user();

        $categoryRequest = CategoryRequest::where('id', $id)
            ->where('shop_id', $shopId)
            ->where('admin_id', $admin->id)
            ->firstOrFail();

        if ($categoryRequest->status !== 'pending') {
            return response()->json([
                'message' => 'Cannot delete a request that has already been processed.'
            ], 422);
        }

        $categoryRequest->delete();

        return response()->json([
            'message' => 'Category request cancelled and deleted successfully.'
        ]);
    }
           // SUPERADMIN METHODS   
                                    
    public function index(Request $request){
        $request->validate([
            'status' => ['nullable', Rule::in(['pending', 'approved', 'rejected'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        
        $query = CategoryRequest::with([
            'shop:id,shop_name',
            'admin:id,name,email',
            'suggestedParent:id,name',
        ]);
        
        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        $requests = $query->latest()->paginate($request->get('per_page', 15));

        return response()->json([
            'status' => 'success',
            'data'   => $requests,
        ]);
    }

    public function approve(Request $request, $id){
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'parent_id' => [
                'nullable',
                'integer',
                Rule::exists('categories', 'id')
                    ->whereNull('deleted_at')
                    ->where('is_active', true),
            ],
            'commission_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'admin_note' => ['nullable', 'string', 'max:500'],
        ]);

        DB::transaction(function () use ($id, $validated) {

            $categoryRequest = CategoryRequest::whereKey($id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($categoryRequest->status !== 'pending') {
                throw ValidationException::withMessages([
                    'request' => ['This request has already been processed.'],
                ]);
            }

            // Use the selected parent, or fall back to the suggested parent.
            $parentId = $validated['parent_id']
                ?? $categoryRequest->suggested_parent_id;

            // Check the fallback parent too, because it wasn't supplied by the admin.
            if ($parentId && !Category::where('id', $parentId)
                ->where('is_active', true)
                ->exists()) {
                throw ValidationException::withMessages([
                    'parent_id' => ['The selected parent category is no longer active or available.'],
                ]);
            }

            // Prevent duplicate names, including soft-deleted categories.
            $duplicateExists = Category::withTrashed()
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($validated['name'])])
                ->exists();

            if ($duplicateExists) {
                throw ValidationException::withMessages([
                    'name' => ['A category with this name already exists.'],
                ]);
            }

            $category = new Category();
            $category->name = $validated['name'];
            $category->parent_id = $parentId;
            $category->commission_rate = $validated['commission_rate'] ?? null;
            $category->is_active = true;
            $category->save();

            // Attach the new category to the requesting shop.
            if ($categoryRequest->shop) {
                $categoryRequest->shop->categories()
                    ->syncWithoutDetaching([$category->id]);
            }

            $categoryRequest->update([
                'status' => 'approved',
                'admin_note' => $validated['admin_note']
                    ?? 'Approved and attached to your shop.',
            ]);
        });

        return response()->json([
            'message' => 'Category request approved, master category created, and linked to shop successfully.',
        ]);
    }

    public function reject(Request $request, $id){
        $categoryRequest = CategoryRequest::findOrFail($id);

        if ($categoryRequest->status !== 'pending') {
            return response()->json([
                'message' => 'This request has already been processed.'
            ], 422);
        }

        $validated = $request->validate([
            'admin_note' => 'required|string|max:500',
        ]);

        $categoryRequest->update([
            'status'     => 'rejected',
            'admin_note' => $validated['admin_note'],
        ]);

        return response()->json([
            'message' => 'Category request rejected.',
            'data'    => $categoryRequest,
        ]);
    }
}