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
        $cartQuantities = $cart->items
            ->groupBy('shop_product_id')
            ->map(fn ($items) => (int) $items->sum('quantity'));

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
            ->map(function ($items, $shopId) use ($reservedQuantities, $cartQuantities) {

                $shop = $items->first()->shop;

                $subtotal = $items->sum(function ($item) {
                    return $item->quantity *
                        ($item->shopProduct?->effective_price ?? 0);
                });

                $paymentMethods = $shop
                    ? $shop->supportedPaymentMethods()
                    : ['not_supported'];
                $availableCheckoutMethods = [];

                if (
                    in_array('esewa', $paymentMethods, true) ||
                    in_array('khalti', $paymentMethods, true)
                ) {
                    $availableCheckoutMethods[] = 'online';
                }

                if (in_array('cod', $paymentMethods, true)) {
                    $availableCheckoutMethods[] = 'cod';
                }

                return [
                    'shop_id' => $shopId,
                    'shop_name' => $shop?->shop_name ?? 'Unknown Shop',
                    'accepted_payment_methods' => $paymentMethods,
                    'available_checkout_methods' => $availableCheckoutMethods,

                    'subtotal' => round($subtotal, 2),

                    'can_accept_orders' => $shop
                        ? $shop->canAcceptOrders()
                        : false,

                    'items' => $items->map(function ($item) use ($reservedQuantities, $cartQuantities) {

                        $shopProduct = $item->shopProduct;
                        $requestedQuantity = (int) (
                            $cartQuantities[$item->shop_product_id] ?? $item->quantity
                        );

                        $availableStock = $shopProduct
                            ? max(
                                0,
                                (int) $shopProduct->stock -
                                (int) ($reservedQuantities[$item->shop_product_id] ?? 0)
                            )
                            : 0;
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
                            'cart_requested_quantity' => $requestedQuantity,

                            'available_stock' => $availableStock,

                            'available' => $shopProduct
                                && $shopProduct->is_available
                                && $availableStock >= $requestedQuantity,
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
    public function prepare(Request $request): array
    {
        $preview = $this->preview($request);

        $validated = $request->validate([
            'payment_methods' => ['sometimes', 'array'],
            'payment_methods.*' => [
                'required',
                'string',
                'in:online,cod',
            ],
        ]);

        $selectedMethods = $validated['payment_methods'] ?? [];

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

            // eSewa or Khalti means the shop supports Online checkout.
            $supportsOnline =
                in_array('esewa', $methods, true) ||
                in_array('khalti', $methods, true);

            // COD is an independent checkout option.
            $supportsCod = in_array('cod', $methods, true);

            // A shop must support at least one checkout category.
            if (
                in_array('not_supported', $methods, true) ||
                (!$supportsOnline && !$supportsCod)
            ) {
                $unavailableShops[] = [
                    'shop_id' => $shop['shop_id'],
                    'shop_name' => $shop['shop_name'],
                    'reason' => 'This shop does not support checkout.',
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

            /*
            * Default selection:
            * - Online, if supported.
            * - Otherwise COD.
            *
            * If the user has provided a selection, we will validate it against the shop's support.
            */

            if ($providedMethod === null) {
                if (count($shop['available_checkout_methods']) !== 1) {
                    throw ValidationException::withMessages([
                        "payment_methods.{$shopId}" => [
                            "Please choose a checkout method for {$shop['shop_name']}.",
                        ],
                    ]);
                }

                $paymentMethod = $shop['available_checkout_methods'][0];
            } else {
                $paymentMethod = $providedMethod;
            }

            // Only online and cod are valid checkout group categories.
            if (!in_array($paymentMethod, ['online', 'cod'], true)) {
                throw ValidationException::withMessages([
                    "payment_methods.{$shopId}" => [
                        'Please select either online or cod.',
                    ],
                ]);
            }

            // Validate the selected checkout category against shop support.
            if (
                ($paymentMethod === 'online' && !$supportsOnline) ||
                ($paymentMethod === 'cod' && !$supportsCod)
            ) {
                throw ValidationException::withMessages([
                    "payment_methods.{$shopId}" => [
                        "The selected checkout method is not supported by {$shop['shop_name']}.",
                    ],
                ]);
            }

            // Combine shops by checkout category, not by payment provider.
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
            'payment_methods' => 'sometimes|array',
            'payment_methods.*' => 'required|string|in:online,cod',
        ]);

        return DB::transaction(function () use ($request, $validated) {

            // Lock the cart while creating its checkout snapshot.
            $cart = $this->cartService->getOrCreateCart($request);

            $lockedCart = Cart::query()
                ->whereKey($cart->id)
                ->lockForUpdate()
                ->firstOrFail();

            $cartItems = $lockedCart->items()
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $productIds = $cartItems
                ->pluck('shop_product_id')
                ->filter()
                ->unique()
                ->sort()
                ->values();

            // Lock inventory rows in a consistent order.
            if ($productIds->isNotEmpty()) {
                DB::table('shop_products')
                    ->whereIn('id', $productIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
            }

            // Rebuild groups using the locked cart and current inventory data.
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
