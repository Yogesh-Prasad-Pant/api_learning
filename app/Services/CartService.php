<?php

namespace App\Services;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\ShopProduct;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CartService
{
    /**
     * Retrieve or create the authenticated customer's cart,
     * or the guest cart identified by its session token.
     */
    public function getOrCreateCart(Request $request): Cart
    {
        $account = auth('sanctum')->user();

        if ($account instanceof User) {
            return Cart::firstOrCreate([
                'user_id' => $account->id,
            ]);
        }

        // An authenticated non-customer account must not use customer carts.
        if ($account !== null) {
            throw new AuthorizationException(
                'Only customer accounts can access customer carts.'
            );
        }

        $sessionId = $request->header('X-Session-ID')
            ?? $request->header('X-Guest-Token')
            ?? ($request->hasSession()
                ? $request->session()->getId()
                : null);

        if (! $sessionId) {
            throw ValidationException::withMessages([
                'session' => [
                    'A valid customer authentication token or X-Session-ID header is required.',
                ],
            ]);
        }

        return Cart::firstOrCreate([
            'session_id' => $sessionId,
            'user_id' => null,
        ]);
    }

    /**
     * Normalize attributes so equivalent variants match consistently.
     */
    public function normalizeAttributes(?array $attributes): ?array
    {
        if (empty($attributes)) {
            return null;
        }

        ksort($attributes);

        return $attributes;
    }

    /**
     * Ensure a product can currently be purchased.
     */
    private function ensurePurchasable(
        ShopProduct $shopProduct,
        int $quantity
    ): void {
        $shopProduct->loadMissing(['shop.owner', 'product']);

        if (! $shopProduct->product) {
            throw ValidationException::withMessages([
                'product' => ['This product is no longer available.'],
            ]);
        }

        if (! $shopProduct->is_available) {
            throw ValidationException::withMessages([
                'product' => ['This product is currently unavailable.'],
            ]);
        }

        if (! $shopProduct->shop || ! $shopProduct->shop->canAcceptOrders()) {
            throw ValidationException::withMessages([
                'shop' => ['This shop is currently unable to accept orders.'],
            ]);
        }

        if ($quantity < 1 || $quantity > $shopProduct->stock) {
            throw ValidationException::withMessages([
                'quantity' => [
                    "Only {$shopProduct->stock} unit(s) available in stock.",
                ],
            ]);
        }
    }

    /**
     * Add an item or increase the quantity of an existing matching item.
     *
     * Matching requires the same cart, shop product, and normalized attributes.
     */
    public function addItem(
        Cart $cart,
        int $shopProductId,
        int $quantity,
        ?array $attributes = null
    ): CartItem {
        $shopProduct = ShopProduct::findOrFail($shopProductId);

        $normalizedAttributes = $this->normalizeAttributes($attributes);

        $query = CartItem::where('cart_id', $cart->id)
            ->where('shop_product_id', $shopProduct->id);

        if ($normalizedAttributes !== null) {
            $existingItem = $query->get()->first(
                function (CartItem $item) use ($normalizedAttributes) {
                    return $this->normalizeAttributes($item->attributes)
                        === $normalizedAttributes;
                }
            );
        } else {
            $existingItem = $query
                ->whereNull('attributes')
                ->first();
        }

        $currentQuantity = $existingItem
            ? $existingItem->quantity
            : 0;

        $totalQuantity = $currentQuantity + $quantity;

        $this->ensurePurchasable($shopProduct, $totalQuantity);

        if ($existingItem) {
            $existingItem->update([
                'quantity' => $totalQuantity,
            ]);

            return $existingItem->fresh('shopProduct');
        }

        return CartItem::create([
            'cart_id' => $cart->id,
            'shop_id' => $shopProduct->shop_id,
            'shop_product_id' => $shopProduct->id,
            'quantity' => $quantity,
            'attributes' => $normalizedAttributes,
        ])->load('shopProduct');
    }

    /**
     * Merge a guest cart into a customer's cart after registration or login.
     *
     * The operation is atomic. If any item cannot be merged, all changes
     * made by this merge are rolled back and the guest cart remains intact.
     */
    public function mergeGuestCartToUser(
        string $sessionId,
        int $userId
    ): void {
        DB::transaction(function () use ($sessionId, $userId) {
            $guestCart = Cart::whereNull('user_id')
                ->where('session_id', $sessionId)
                ->lockForUpdate()
                ->first();

            if (! $guestCart) {
                return;
            }

            $userCart = Cart::firstOrCreate([
                'user_id' => $userId,
            ]);

            $guestItems = $guestCart->items()
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($guestItems as $item) {
                $this->addItem(
                    $userCart,
                    (int) $item->shop_product_id,
                    (int) $item->quantity,
                    $item->attributes
                );
            }

            // Keep the guest cart record, but prevent the same items
            // from being merged again on a later login.
            $guestCart->items()->delete();
        });
    }

    /**
     * Synchronize client-provided guest cart items into a customer's cart.
     */
    public function syncGuestCart(int $userId, array $items): void
    {
        DB::transaction(function () use ($userId, $items) {
            $userCart = Cart::firstOrCreate([
                'user_id' => $userId,
            ]);

            foreach ($items as $item) {
                $this->addItem(
                    $userCart,
                    (int) $item['shop_product_id'],
                    (int) $item['quantity'],
                    $item['attributes'] ?? null
                );
            }
        });
    }

    /**
     * Update quantity or attributes of an existing cart item.
     */
    public function updateItem(
        Cart $cart,
        int $itemId,
        int $quantity,
        ?array $attributes = null
    ): CartItem {
        $cartItem = CartItem::where('cart_id', $cart->id)
            ->where('id', $itemId)
            ->firstOrFail();

        $shopProduct = $cartItem->shopProduct;

        if (! $shopProduct) {
            throw ValidationException::withMessages([
                'product' => ['This product is no longer available.'],
            ]);
        }

        $this->ensurePurchasable($shopProduct, $quantity);

        $payload = [
            'quantity' => $quantity,
        ];

        if ($attributes !== null) {
            $payload['attributes'] = $this->normalizeAttributes($attributes);
        }

        $cartItem->update($payload);

        return $cartItem->fresh('shopProduct');
    }

    /**
     * Remove one item from the specified cart.
     */
    public function removeItem(Cart $cart, int $itemId): bool
    {
        return (bool) CartItem::where('cart_id', $cart->id)
            ->where('id', $itemId)
            ->delete();
    }

    /**
     * Remove all items from the specified cart.
     */
    public function clearCart(Cart $cart): void
    {
        $cart->items()->delete();
    }
}
