<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Product;
use App\Models\Shop;
use App\Models\ShopProduct;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CartCheckoutWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function customer(): User
    {
        return User::create([
            'name' => 'Test Customer',
            'email' => Str::uuid() . '@example.com',
            'password' => 'password',
            'status' => 'active',
        ]);
    }

    private function shopProduct(
        array $paymentMethods = ['esewa'],
        int $stock = 20,
        bool $available = true,
        bool $canAcceptOrders = true,
        float $price = 100
    ): array {
        $suffix = Str::uuid();

        $admin = Admin::forceCreate([
            'name' => 'Test Owner',
            'email' => $suffix . '@owner.test',
            'password' => 'password',
            'role' => 'admin',
            'status' => $canAcceptOrders ? 'active' : 'suspended',
            'kyc_status' => $canAcceptOrders ? 'verified' : 'pending',
            'is_verified' => $canAcceptOrders,
        ]);

        $shop = Shop::forceCreate([
            'admin_id' => $admin->id,
            'shop_name' => 'Test Shop ' . $suffix,
            'slug' => 'test-shop-' . $suffix,
            'status' => $canAcceptOrders ? 'active' : 'inactive',
            'accepted_payment_methods' => $paymentMethods,
        ]);

        $product = Product::create([
            'name' => 'Test Product ' . $suffix,
            'slug' => 'test-product-' . $suffix,
        ]);

        $shopProduct = ShopProduct::forceCreate([
            'shop_id' => $shop->id,
            'product_id' => $product->id,
            'price' => $price,
            'stock' => $stock,
            'is_available' => $available,
        ]);

        return [
            'admin' => $admin,
            'shop' => $shop,
            'product' => $product,
            'shopProduct' => $shopProduct,
        ];
    }

    private function addCartItem(
        User $user,
        int $shopProductId,
        int $quantity = 1,
        ?array $attributes = null
    ) {
        return $this->actingAs($user, 'sanctum')
            ->postJson('/customer/cart', [
                'shop_product_id' => $shopProductId,
                'quantity' => $quantity,
                'attributes' => $attributes,
            ]);
    }

    public function test_customer_can_add_product_to_cart(): void
    {
        $user = $this->customer();
        $fixture = $this->shopProduct();

        $this->addCartItem($user, $fixture['shopProduct']->id, 2)
            ->assertCreated()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('cart_items', [
            'shop_product_id' => $fixture['shopProduct']->id,
            'quantity' => 2,
        ]);
    }

    public function test_matching_cart_items_are_combined_after_normalizing_attributes(): void
    {
        $user = $this->customer();
        $fixture = $this->shopProduct();

        $this->addCartItem(
            $user,
            $fixture['shopProduct']->id,
            1,
            ['color' => 'red', 'size' => 'M']
        )->assertCreated();

        $this->addCartItem(
            $user,
            $fixture['shopProduct']->id,
            2,
            ['size' => 'M', 'color' => 'red']
        )->assertCreated();

        $this->assertDatabaseCount('cart_items', 1);

        $this->assertDatabaseHas('cart_items', [
            'shop_product_id' => $fixture['shopProduct']->id,
            'quantity' => 3,
        ]);
    }

    public function test_customer_cannot_add_unavailable_product(): void
    {
        $user = $this->customer();
        $fixture = $this->shopProduct(available: false);

        $this->addCartItem($user, $fixture['shopProduct']->id)
            ->assertUnprocessable();

        $this->assertDatabaseCount('cart_items', 0);
    }

    public function test_customer_cannot_add_more_than_available_stock(): void
    {
        $user = $this->customer();
        $fixture = $this->shopProduct(stock: 2);

        $this->addCartItem($user, $fixture['shopProduct']->id, 3)
            ->assertUnprocessable();

        $this->assertDatabaseCount('cart_items', 0);
    }

    public function test_customer_cannot_add_product_from_shop_that_cannot_accept_orders(): void
    {
        $user = $this->customer();
        $fixture = $this->shopProduct(canAcceptOrders: false);

        $this->addCartItem($user, $fixture['shopProduct']->id)
            ->assertUnprocessable();

        $this->assertDatabaseCount('cart_items', 0);
    }

    public function test_customer_cannot_modify_another_customers_cart_item(): void
    {
        $firstCustomer = $this->customer();
        $secondCustomer = $this->customer();
        $fixture = $this->shopProduct();

        $this->addCartItem($firstCustomer, $fixture['shopProduct']->id)
            ->assertCreated();

        $item = CartItem::firstOrFail();

        $this->actingAs($secondCustomer, 'sanctum')
            ->putJson("/customer/cart/{$item->id}", [
                'quantity' => 5,
            ])
            ->assertNotFound();

        $this->assertDatabaseHas('cart_items', [
            'id' => $item->id,
            'quantity' => 1,
        ]);
    }

    public function test_guest_carts_are_separated_by_session_id(): void
    {
        $fixture = $this->shopProduct();

        $this->withHeaders([
            'X-Session-ID' => 'guest-session-one',
        ])->postJson('/customer/cart', [
            'shop_product_id' => $fixture['shopProduct']->id,
            'quantity' => 2,
        ])->assertCreated();

        $this->withHeaders([
            'X-Session-ID' => 'guest-session-two',
        ])->getJson('/customer/cart/count')
            ->assertOk()
            ->assertJsonPath('data.item_count', 0);

        $this->withHeaders([
            'X-Session-ID' => 'guest-session-one',
        ])->getJson('/customer/cart/count')
            ->assertOk()
            ->assertJsonPath('data.item_count', 2);
    }

    public function test_customer_can_update_cart_item_quantity(): void
    {
        $user = $this->customer();
        $fixture = $this->shopProduct();

        $this->addCartItem($user, $fixture['shopProduct']->id)
            ->assertCreated();

        $item = CartItem::firstOrFail();

        $this->actingAs($user, 'sanctum')
            ->putJson("/customer/cart/{$item->id}", [
                'quantity' => 4,
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('cart_items', [
            'id' => $item->id,
            'quantity' => 4,
        ]);
    }

    public function test_customer_can_remove_and_clear_cart_items(): void
    {
        $user = $this->customer();
        $first = $this->shopProduct();
        $second = $this->shopProduct();

        $this->addCartItem($user, $first['shopProduct']->id)
            ->assertCreated();

        $this->addCartItem($user, $second['shopProduct']->id)
            ->assertCreated();

        $firstItem = CartItem::where(
            'shop_product_id',
            $first['shopProduct']->id
        )->firstOrFail();

        $this->actingAs($user, 'sanctum')
            ->deleteJson("/customer/cart/{$firstItem->id}")
            ->assertOk();

        $this->assertDatabaseMissing('cart_items', [
            'id' => $firstItem->id,
        ]);

        $this->actingAs($user, 'sanctum')
            ->deleteJson('/customer/cart/clear')
            ->assertOk();

        $cart = Cart::where('user_id', $user->id)->firstOrFail();

        $this->assertDatabaseMissing('cart_items', [
            'cart_id' => $cart->id,
        ]);
    }

    public function test_checkout_preview_calculates_current_prices_and_stock(): void
    {
        $user = $this->customer();
        $fixture = $this->shopProduct(
            paymentMethods: ['esewa'],
            stock: 10,
            price: 150
        );

        $this->addCartItem($user, $fixture['shopProduct']->id, 2)
            ->assertCreated();

        $this->actingAs($user, 'sanctum')
            ->getJson('/customer/checkout/preview')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.grand_total', 300)
            ->assertJsonPath('data.shops.0.items.0.available', true)
            ->assertJsonPath('data.shops.0.items.0.available_stock', 10);
    }

    public function test_checkout_combines_esewa_and_khalti_shops_into_one_online_group_and_cod_separately(): void
    {
        $user = $this->customer();

        $esewaShop = $this->shopProduct(
            paymentMethods: ['esewa'],
            price: 100
        );

        $khaltiShop = $this->shopProduct(
            paymentMethods: ['khalti'],
            price: 200
        );

        $codShop = $this->shopProduct(
            paymentMethods: ['cod'],
            price: 50
        );

        $this->addCartItem($user, $esewaShop['shopProduct']->id)
            ->assertCreated();

        $this->addCartItem($user, $khaltiShop['shopProduct']->id)
            ->assertCreated();

        $this->addCartItem($user, $codShop['shopProduct']->id)
            ->assertCreated();

        $this->actingAs($user, 'sanctum')
            ->postJson('/customer/checkout/prepare', [
                'payment_methods' => [
                    $esewaShop['shop']->id => 'online',
                    $khaltiShop['shop']->id => 'online',
                    $codShop['shop']->id => 'cod',
                ],
            ])
            ->assertOk()
            ->assertJsonCount(2, 'data.groups');

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/customer/checkout/prepare', [
                'payment_methods' => [
                    $esewaShop['shop']->id => 'online',
                    $khaltiShop['shop']->id => 'online',
                    $codShop['shop']->id => 'cod',
                ],
            ]);

        $response->assertOk();

        $groups = collect($response->json('data.groups'))
            ->keyBy('payment_method');

        $this->assertEquals(300, $groups['online']['subtotal']);
        $this->assertEquals(50, $groups['cod']['subtotal']);

        $this->assertCount(2, $groups['online']['shops']);
        $this->assertCount(1, $groups['cod']['shops']);
    }

    public function test_checkout_rejects_payment_selection_for_shop_not_in_cart(): void
    {
        $user = $this->customer();
        $fixture = $this->shopProduct();

        $this->addCartItem($user, $fixture['shopProduct']->id)
            ->assertCreated();

        $this->actingAs($user, 'sanctum')
            ->postJson('/customer/checkout/prepare', [
                'payment_methods' => [
                    999999 => 'online',
                ],
            ])
            ->assertUnprocessable();
    }

    public function test_checkout_rejects_payment_method_not_supported_by_shop(): void
    {
        $user = $this->customer();
        $fixture = $this->shopProduct(paymentMethods: ['esewa']);

        $this->addCartItem($user, $fixture['shopProduct']->id)
            ->assertCreated();

        $this->actingAs($user, 'sanctum')
            ->postJson('/customer/checkout/prepare', [
                'payment_methods' => [
                    $fixture['shop']->id => 'cod',
                ],
            ])
            ->assertUnprocessable();
    }

    public function test_checkout_draft_saves_group_and_item_snapshots(): void
    {
        $user = $this->customer();

        $onlineOne = $this->shopProduct(
            paymentMethods: ['esewa'],
            price: 100
        );

        $onlineTwo = $this->shopProduct(
            paymentMethods: ['khalti'],
            price: 200
        );

        $cod = $this->shopProduct(
            paymentMethods: ['cod'],
            price: 50
        );

        $this->addCartItem($user, $onlineOne['shopProduct']->id, 2)
            ->assertCreated();

        $this->addCartItem($user, $onlineTwo['shopProduct']->id, 1)
            ->assertCreated();

        $this->addCartItem($user, $cod['shopProduct']->id, 1)
            ->assertCreated();

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/customer/checkout', [
                'customer_name' => 'Test Customer',
                'customer_phone' => '9800000000',
                'shipping_address' => [
                    'address_line_1' => 'Test Street',
                    'city' => 'Kathmandu',
                    'country' => 'Nepal',
                ],
                'payment_methods' => [
                    $onlineOne['shop']->id => 'online',
                    $onlineTwo['shop']->id => 'online',
                    $cod['shop']->id => 'cod',
                ],
            ]);

        $response->assertCreated()
            ->assertJsonPath('success', true);

        $this->assertDatabaseCount('checkouts', 1);
        $this->assertDatabaseCount('checkout_groups', 2);
        $this->assertDatabaseCount('checkout_group_items', 3);

        $this->assertDatabaseHas('checkout_groups', [
            'payment_method' => 'online',
            'subtotal' => 400,
            'total_amount' => 400,
        ]);

        $this->assertDatabaseHas('checkout_groups', [
            'payment_method' => 'cod',
            'subtotal' => 50,
            'total_amount' => 50,
        ]);

        $this->assertDatabaseHas('checkouts', [
            'user_id' => $user->id,
            'customer_name' => 'Test Customer',
            'status' => 'draft',
        ]);
    }

    public function test_checkout_draft_requires_customer_and_shipping_information(): void
    {
        $user = $this->customer();

        $this->actingAs($user, 'sanctum')
            ->postJson('/customer/checkout', [])
            ->assertUnprocessable();

        $this->assertDatabaseCount('checkouts', 0);
    }
}
