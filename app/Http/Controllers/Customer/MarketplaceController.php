<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Models\ShopProduct;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MarketplaceController extends Controller
{
    /**
     * Global product discovery feed.
     */
    public function index(Request $request): JsonResponse
    {
        // Validate marketplace filters.
        $filters = $request->validate([
            'q' => 'sometimes|nullable|string|max:100',
            'category_id' => 'sometimes|nullable|integer|exists:categories,id',
            'brand_id' => 'sometimes|nullable|integer|exists:brands,id',

            'latitude' => 'sometimes|required_with:longitude|numeric|between:-90,90',
            'longitude' => 'sometimes|required_with:latitude|numeric|between:-180,180',
            'radius' => 'sometimes|numeric|min:1|max:100',

            'sort' => 'sometimes|in:nearest,cheapest,expensive,latest',
            'per_page' => 'sometimes|integer|min:1|max:100',
        ]);

        $userLat = $filters['latitude'] ?? null;
        $userLng = $filters['longitude'] ?? null;
        $hasCoordinates = $userLat !== null && $userLng !== null;

        $radius = $filters['radius'] ?? 10;
        $perPage = $filters['per_page'] ?? 20;

        // Load product and shop information.
        $query = ShopProduct::query()
            ->select('shop_products.*')
            ->with([
                'product' => function ($q) {
                    $q->select(
                        'id',
                        'category_id',
                        'brand_id',
                        'name',
                        'slug',
                        'catalog_image'
                    )->with([
                        'category:id,name,slug',
                        'brand:id,name,slug,logo',
                        'images:id,product_id,image_path,sort_order',
                    ]);
                },
                'shop' => function ($q) {
                    $q->select(
                        'id',
                        'shop_name',
                        'slug',
                        'logo',
                        'rating',
                        'address',
                        'latitude',
                        'longitude',
                        'is_open'
                    );
                },
            ])
            ->where('shop_products.is_available', true)
            ->where('shop_products.stock', '>', 0)
            ->whereHas('product')
            ->whereHas('shop', function ($shopQuery) {
                $shopQuery->where('status', 'active')
                    ->whereHas('owner', function ($ownerQuery) {
                        $ownerQuery->where('status', 'active')
                            ->where('kyc_status', 'verified')
                            ->where('is_verified', true);
                    });
            });

        // Calculate distance in the main query when coordinates are provided.
        if ($hasCoordinates) {
            $query->join(
                'shops',
                'shops.id',
                '=',
                'shop_products.shop_id'
            );

            $distanceFormula = '
                (6371 * ACOS(
                    LEAST(1, GREATEST(-1,
                        COS(RADIANS(?))
                        * COS(RADIANS(shops.latitude))
                        * COS(RADIANS(shops.longitude) - RADIANS(?))
                        + SIN(RADIANS(?))
                        * SIN(RADIANS(shops.latitude))
                    ))
                ))
            ';

            $query->selectRaw(
                "{$distanceFormula} AS distance",
                [$userLat, $userLng, $userLat]
            );

            $query->whereNotNull('shops.latitude')
                ->whereNotNull('shops.longitude')
                ->whereRaw(
                    "{$distanceFormula} <= ?",
                    [$userLat, $userLng, $userLat, $radius]
                );
        }

        // Search products and shops.
        if (!empty($filters['q'])) {
            $keyword = $filters['q'];

            $query->where(function ($q) use ($keyword) {
                $q->whereHas('product', function ($productQuery) use ($keyword) {
                    $productQuery->where('name', 'like', "%{$keyword}%")
                        ->orWhere('description', 'like', "%{$keyword}%");
                })
                ->orWhereHas('shop', function ($shopQuery) use ($keyword) {
                    $shopQuery->where('shop_name', 'like', "%{$keyword}%");
                });
            });
        }

        // Category filter.
        if (!empty($filters['category_id'])) {
            $query->whereHas('product', function ($q) use ($filters) {
                $q->where('category_id', $filters['category_id']);
            });
        }

        // Brand filter.
        if (!empty($filters['brand_id'])) {
            $query->whereHas('product', function ($q) use ($filters) {
                $q->where('brand_id', $filters['brand_id']);
            });
        }

        // Sorting.
        $sort = $filters['sort'] ?? null;

        switch ($sort) {
            case 'cheapest':
                $now = now()->toDateTimeString();

                $query->orderByRaw(
                    'CASE
                        WHEN shop_products.sale_price > 0
                            AND (shop_products.sale_start IS NULL OR shop_products.sale_start <= ?)
                            AND (shop_products.sale_end IS NULL OR shop_products.sale_end >= ?)
                        THEN shop_products.sale_price
                        ELSE shop_products.price
                    END ASC',
                    [$now, $now]
                );
                break;

            case 'expensive':
                $now = now()->toDateTimeString();

                $query->orderByRaw(
                    'CASE
                        WHEN shop_products.sale_price > 0
                            AND (shop_products.sale_start IS NULL OR shop_products.sale_start <= ?)
                            AND (shop_products.sale_end IS NULL OR shop_products.sale_end >= ?)
                        THEN shop_products.sale_price
                        ELSE shop_products.price
                    END DESC',
                    [$now, $now]
                );
                break;

            case 'nearest':
                if ($hasCoordinates) {
                    $query->orderBy('distance');
                } else {
                    $query->latest('shop_products.id');
                }
                break;

            case 'latest':
                $query->latest('shop_products.id');
                break;

            default:
                if ($hasCoordinates) {
                    $query->orderBy('distance');
                } else {
                    $query->latest('shop_products.id');
                }
                break;
        }

        $products = $query->paginate($perPage);
        $products->getCollection()->each(function ($item) {
            $item->append('effective_price');

            $item->local_image_url = $item->local_image
                ? asset('storage/' . $item->local_image)
                : null;

            if ($item->shop) {
                $item->shop->logo_url = $item->shop->logo
                    ? asset('storage/' . $item->shop->logo)
                    : null;
            }

            $product = $item->product;

            if (!$product) {
                return;
            }

            $product->catalog_image_url = $product->catalog_image
                ? asset('storage/' . $product->catalog_image)
                : null;

            if ($product->brand) {
                $product->brand->logo_url = $product->brand->logo
                    ? asset('storage/' . $product->brand->logo)
                    : null;
            }

            $product->images->each(function ($image) {
                $image->image_url = $image->image_path
                    ? asset('storage/' . $image->image_path)
                    : null;
            });
        });

        return response()->json([
            'success' => true,
            'data' => $products,
        ], 200);
    }
}
