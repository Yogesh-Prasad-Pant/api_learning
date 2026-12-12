<?php

namespace App\Services;

use Illuminate\Http\Request;
use App\Models\Cart;
use Illuminate\Validation\ValidationException;
use App\Models\Checkout;
use Illuminate\Support\Facades\DB;
use App\Models\StockReservation;

class CheckoutPreparationService
{
    public function __construct(
        protected CartService $cartService
    ) {}

    public function preview(Request $request): array{
        $cart = $this->cartService->getOrCreateCart($request);

        $cart->load([
            'items.shop.owner',
            'items.shopProduct.product',
        ]);
        // Get the shop products currently present in this cart.
        $shopProductIds = $cart->items
            ->pluck('shop_product_id')
            ->filter()
            ->unique()
            ->values();

        // Calculate quantities held by active, unexpired reservations.
        $reservedQuantities = StockReservation::query()
            ->whereIn('shop_product_id', $shopProductIds)
            ->where('status', 'active')
            ->where('expires_at', '>', now())
            ->selectRaw('shop_product_id, SUM(quantity) as reserved_quantity')
            ->groupBy('shop_product_id')
            ->pluck('reserved_quantity', 'shop_product_id');

        $shops = $cart->items
            ->groupBy('shop_id')
            ->map(function ($items, $shopId) use ($reservedQuantities) {

                $shop = $items->first()->shop;

                $subtotal = $items->sum(function ($item) {
                    return $item->quantity *
                        ($item->shopProduct?->effective_price ?? 0);
                });

                $paymentMethods = $shop
                    ? $shop->supportedPaymentMethods()
                    : ['not_supported'];

                return [
                    'shop_id' => $shopId,
                    'shop_name' => $shop?->shop_name ?? 'Unknown Shop',

                    'accepted_payment_methods' => $paymentMethods,

                    'subtotal' => round($subtotal, 2),

                    'can_accept_orders' => $shop
                        ? $shop->canAcceptOrders()
                        : false,

                    'items' => $items->map(function ($item) use ($reservedQuantities) {

                        $shopProduct = $item->shopProduct;

                        return [
                            'cart_item_id' => $item->id,
                            'shop_product_id' => $item->shop_product_id,
                            'quantity' => $item->quantity,
                            'attributes' => $item->attributes,

                            'unit_price' => $shopProduct
                                ? $shopProduct->effective_price
                                : 0,

                            'line_total' => $shopProduct
                                ? round(
                                    $item->quantity * $shopProduct->effective_price,
                                    2
                                )
                                : 0,
                            'available_stock' => $shopProduct
                            ? max(
                                0,
                                (int) $shopProduct->stock -
                                (int) ($reservedQuantities[$item->shop_product_id] ?? 0)
                            )
                            : 0,

                        'available' => $shopProduct
                            && $shopProduct->is_available
                            && (
                                (int) $shopProduct->stock -
                                (int) ($reservedQuantities[$item->shop_product_id] ?? 0)
                            ) >= (int) $item->quantity,
                        ];
                    })->values(),
                ];
            })->values();

        return [
            'cart_id' => $cart->id,
            'grand_total' => round($shops->sum('subtotal'), 2),
            'shops' => $shops,
        ];
    }
    public function prepare(Request $request): array{
        $preview = $this->preview($request);

        $selectedMethods = $request->input('payment_methods', []);

        if (!is_array($selectedMethods)) {
            throw ValidationException::withMessages([
                'payment_methods' => ['Payment methods must be an array.'],
            ]);
        }

        // Reject payment selections for shops that are not in this cart.
        $cartShopIds = collect($preview['shops'])
            ->pluck('shop_id')
            ->map(fn ($id) => (string) $id)
            ->all();

        foreach (array_keys($selectedMethods) as $shopId) {
            if (!in_array((string) $shopId, $cartShopIds, true)) {
                throw ValidationException::withMessages([
                    "payment_methods.{$shopId}" => [
                        'This shop is not part of your current cart.',
                    ],
                ]);
            }
        }

        $groups = [];
        $unavailableShops = [];

        foreach ($preview['shops'] as $shop) {
            $shopId = (string) $shop['shop_id'];
            $methods = array_values(array_unique(
                $shop['accepted_payment_methods'] ?? []
            ));

            // No valid payment method, or online checkout is unsupported.
            if (
                empty($methods) ||
                in_array('not_supported', $methods, true)
            ) {
                $unavailableShops[] = [
                    'shop_id' => $shop['shop_id'],
                    'shop_name' => $shop['shop_name'],
                    'reason' => 'This shop does not support online checkout.',
                ];

                continue;
            }

            if (!$shop['can_accept_orders']) {
                $unavailableShops[] = [
                    'shop_id' => $shop['shop_id'],
                    'shop_name' => $shop['shop_name'],
                    'reason' => 'This shop cannot currently accept orders.',
                ];

                continue;
            }

            $hasUnavailableItems = collect($shop['items'])
                ->contains(fn ($item) => !$item['available']);

            if ($hasUnavailableItems) {
                $unavailableShops[] = [
                    'shop_id' => $shop['shop_id'],
                    'shop_name' => $shop['shop_name'],
                    'reason' => 'One or more products are unavailable or have insufficient stock.',
                ];

                continue;
            }

            $providedMethod = $selectedMethods[$shopId] ?? null;

            // Automatically select the only supported method.
            if (count($methods) === 1) {
                $paymentMethod = $methods[0];

                // Do not silently accept a conflicting client selection.
                if (
                    $providedMethod !== null &&
                    $providedMethod !== $paymentMethod
                ) {
                    throw ValidationException::withMessages([
                        "payment_methods.{$shopId}" => [
                            "This shop only supports {$paymentMethod}.",
                        ],
                    ]);
                }
            } else {
                // Multiple supported methods require an explicit choice.
                if (!is_string($providedMethod) || $providedMethod === '') {
                    throw ValidationException::withMessages([
                        "payment_methods.{$shopId}" => [
                            "Please select a payment method for {$shop['shop_name']}.",
                        ],
                    ]);
                }

                if (!in_array($providedMethod, $methods, true)) {
                    throw ValidationException::withMessages([
                        "payment_methods.{$shopId}" => [
                            "The selected payment method is not supported by {$shop['shop_name']}.",
                        ],
                    ]);
                }

                $paymentMethod = $providedMethod;
            }

            // Combine shops that use the same payment method.
            if (!isset($groups[$paymentMethod])) {
                $groups[$paymentMethod] = [
                    'payment_method' => $paymentMethod,
                    'subtotal' => 0,
                    'shops' => [],
                ];
            }

            $groups[$paymentMethod]['subtotal'] += $shop['subtotal'];
            $groups[$paymentMethod]['shops'][] = $shop;
        }

        foreach ($groups as &$group) {
            $group['subtotal'] = round($group['subtotal'], 2);
        }

        unset($group);

        return [
            'cart_id' => $preview['cart_id'],
            'groups' => array_values($groups),
            'unavailable_shops' => $unavailableShops,
        ];
    }
    public function createDraft(Request $request): Checkout{
        $validated = $request->validate([
            'customer_name' => 'required|string|max:255',
            'customer_phone' => 'required|string|max:30',
            'shipping_address' => 'required|array',
            'billing_address' => 'nullable|array',
            'customer_note' => 'nullable|string|max:1000',
            'payment_methods' => 'nullable|array',
        ]);

        return DB::transaction(function () use ($request, $validated) {

            // Rebuild the groups using the current cart data.
            $prepared = $this->prepare($request);

            if (empty($prepared['groups'])) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'checkout' => [
                        'There are no available shops to check out.',
                    ],
                ]);
            }

            $checkout = Checkout::create([
                'user_id' => $request->user()->id,
                'customer_name' => $validated['customer_name'],
                'customer_phone' => $validated['customer_phone'],
                'shipping_address' => $validated['shipping_address'],
                'billing_address' => $validated['billing_address'] ?? null,
                'customer_note' => $validated['customer_note'] ?? null,
                'status' => 'draft',
            ]);

            foreach ($prepared['groups'] as $group) {

                // Calculate the group subtotal from the item snapshots.
                $groupSubtotal = collect($group['shops'])
                    ->sum(function ($shop) {
                        return collect($shop['items'])
                            ->sum(fn ($item) => (float) $item['line_total']);
                    });

                $groupSubtotal = round($groupSubtotal, 2);

                $checkoutGroup = $checkout->groups()->create([
                    'payment_method' => $group['payment_method'],
                    'subtotal' => $groupSubtotal,
                    'shipping_cost' => 0,
                    'discount_amount' => 0,
                    'total_amount' => $groupSubtotal,
                    'status' => 'pending',
                ]);

                // Save the products and quantities belonging to this group.
                foreach ($group['shops'] as $shop) {
                    foreach ($shop['items'] as $item) {
                        $checkoutGroup->items()->create([
                            'cart_item_id' => $item['cart_item_id'],
                            'shop_product_id' => $item['shop_product_id'],
                            'quantity' => $item['quantity'],
                            'unit_price' => $item['unit_price'],
                            'line_total' => $item['line_total'],
                            'attributes' => $item['attributes'],
                        ]);
                    }
                }

            }

            return $checkout->load('groups');
        });
    }


}
