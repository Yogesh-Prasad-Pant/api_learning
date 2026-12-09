<?php
namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Models\ShopProduct;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StorefrontController extends Controller
{
    /**
     * Get single shop profile details and active shop products.
     * Route: GET /api/v1/shops/{slug}
     */
    public function show(Request $request, string $slug): JsonResponse
    {
        $filters = $request->validate([
                'search' => 'sometimes|nullable|string|max:100',
                'category_id' => 'sometimes|nullable|integer|exists:categories,id',
            ]);
        // 1. Fetch active shop profile using exact model attributes
        $shop = Shop::where('slug', $slug)->where('status', 'active')
                                          ->whereHas('owner', function ($ownerQuery) {
                                                $ownerQuery->where('status', 'active')
                                                            ->where('kyc_status', 'verified')
                                                            ->where('is_verified', true);
                                            })
            ->firstOrFail([
                'id',
                'admin_id',
                'shop_name',
                'slug',
                'description',
                'logo',
                'cover_image',
                'theme_color',
                'business_email',
                'contact_no',
                'address',
                'map_location',
                'latitude',
                'longitude',
                'is_open',
                'opening_hours',
                'rating',
                'reviews_count',
                'social_links',
                'meta_title',
                'meta_description',
            ]);

        // 2. Base query using ShopProduct model relationships
        $query = ShopProduct::with([
            'product' => function ($q) {
                $q->select('id', 'category_id', 'brand_id', 'name', 'slug', 'unit', 'catalog_image')
                  ->with([
                      'category:id,name,slug',
                      'brand:id,name,slug,logo',
                      'images:id,product_id,image_path,sort_order'
                  ]);
            },
        ])
        ->where('shop_id', $shop->id)
        ->where('is_available', true)
        ->where('stock', '>', 0);

        // 3. Search within this shop by product name or shop-specific SKU
        if (!empty($filters['search'])) {
            $search = $filters['search'];

            $query->where(function ($query) use ($search) {
                $query->whereHas('product', function ($productQuery) use ($search) {
                    $productQuery->where('name', 'like', "%{$search}%");
                })
                ->orWhere('shop_products.shop_sku', 'like', "%{$search}%");
            });
        }

        // 4. Filter by category
        if (!empty($filters['category_id'])) {
            $categoryId = $filters['category_id'];

            $query->whereHas('product', function ($productQuery) use ($categoryId) {
                $productQuery->where('category_id', $categoryId);
            });
        }

        // 5. Featured / On Sale products
        $now = now()->toDateTimeString();
        $saleProducts = (clone $query)
            ->whereNotNull('sale_price')
            ->where('sale_price', '>', 0)
            ->where(function ($q) use ($now) {
                $q->whereNull('sale_start')
                    ->orWhere('sale_start', '<=', $now);
            })
            ->where(function ($q) use ($now) {
                $q->whereNull('sale_end')
                    ->orWhere('sale_end', '>=', $now);
            })
            ->latest('shop_products.id')
            ->take(6)
            ->get()
            ->each(fn($sp) => $sp->append('effective_price'));

        // 6. Paginated shop inventory
        $products = $query->latest('id')->paginate(16);
        $products->getCollection()->each(fn($sp) => $sp->append('effective_price'));
        // Add public image URLs to the shop
        $shop->logo_url = $shop->logo
            ? asset('storage/' . $shop->logo)
            : null;

        $shop->cover_image_url = $shop->cover_image
            ? asset('storage/' . $shop->cover_image)
            : null;

        // Add public image URLs to products and their relationships
        $addImageUrls = function ($shopProducts) {
            $shopProducts->each(function ($shopProduct) {
                $product = $shopProduct->product;
                $shopProduct->local_image_url = $shopProduct->local_image
                    ? asset('storage/' . $shopProduct->local_image)
                    : null;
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
        };

        $addImageUrls($saleProducts);
        $addImageUrls($products->getCollection());

        return response()->json([
            'success' => true,
            'message' => 'Shop storefront retrieved successfully.',
            'data'    => [
                'branding' => [
                    'theme_color' => $shop->theme_color ?? '#4A90E2',
                    'logo'        => $shop->logo_url,
                    'cover_image' => $shop->cover_image_url,
                ],
                'shop'          => $shop,
                'sale_products' => $saleProducts,
                'products'      => $products,
            ],
        ]);
    }
}