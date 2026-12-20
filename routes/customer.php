<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Customer\CustomerAuthController;
use App\Http\Controllers\Customer\CustomerController;
use App\Http\Controllers\Customer\CustomerAddressController;
use App\Http\Controllers\Customer\CartController;
use App\Http\Controllers\Customer\OrderController as CustomerOrderController;
use App\Http\Controllers\Customer\MarketplaceController;
use App\Http\Controllers\Customer\StorefrontController;
use App\Http\Controllers\Customer\DashboardController as CustomerDashboardController;
use App\Http\Controllers\Customer\BrandController;
use App\Http\Controllers\Admin\CategoryController;
use App\Http\Controllers\Customer\CheckoutController;
use App\Http\Controllers\Customer\OrderReturnController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\Customer\ReviewController;
use App\Http\Controllers\Customer\PublicReviewController;
           
// Public Customer Routes
Route::get('/categories', [CategoryController::class, 'getCategories']);
Route::get('/brands', [BrandController::class, 'index']);
Route::get('/brands/{slug}', [BrandController::class, 'show']);

Route::middleware('throttle:5,1')->group(function () {
    Route::post('/register', [CustomerAuthController::class, 'register']);
    Route::post('/login', [CustomerAuthController::class, 'login']);
    Route::post('/forgot-password', [CustomerAuthController::class, 'forgotPassword']);
    Route::post('/reset-password', [CustomerAuthController::class, 'resetPassword']);
});

Route::get('/shops/{slug}', [StorefrontController::class, 'show']);
Route::get('/marketplace/products', [MarketplaceController::class, 'index']);

Route::get('/shops/{slug}/reviews', [PublicReviewController::class, 'shopReviews']);
Route::get('/products/{slug}/reviews', [PublicReviewController::class, 'productReviews']);

// Protected Customer Routes
Route::middleware(['auth:sanctum', 'customer.only'])->group(function () {
    Route::post('/change-password', [CustomerAuthController::class, 'changePassword']);
    Route::post('/logout', [CustomerAuthController::class, 'logout']);
    Route::get('/profile', [CustomerController::class, 'profile']);
    Route::post('/profile', [CustomerController::class, 'updateProfile']);
    Route::post('/deactivate', [CustomerController::class, 'deactivateAccount']);

    Route::prefix('dashboard')->group(function () {
        Route::get('/', [CustomerDashboardController::class, 'index']);
        Route::get('/orders-history', [CustomerDashboardController::class, 'orderHistory']);
        Route::get('/orders-details/{orderNumber}', [CustomerDashboardController::class, 'orderDetails']);
    });

    Route::prefix('addresses')->group(function () {
        Route::get('/', [CustomerAddressController::class, 'index']);
        Route::post('/', [CustomerAddressController::class, 'store']);
        Route::put('/{customerAddress}', [CustomerAddressController::class, 'update']);
        Route::patch('/default/{customerAddress}', [CustomerAddressController::class, 'setDefault']);
        Route::delete('/{customerAddress}', [CustomerAddressController::class, 'destroy']);
        Route::get('/show/{customerAddress}', [CustomerAddressController::class, 'show']);
    });

    
    Route::prefix('checkout')->group(function () {
        Route::get('/preview', [CheckoutController::class, 'preview']);
        Route::post('/prepare', [CheckoutController::class, 'prepare']);
        Route::post('/', [CheckoutController::class, 'store']);
        Route::post('/{checkoutId}/reserve', [CheckoutController::class, 'reserveCheckout'])->whereNumber('checkoutId');
        Route::post('/{checkoutId}/release', [CheckoutController::class, 'releaseCheckout'])->whereNumber('checkoutId');
        Route::post('/{checkoutId}/groups/{groupId}/place', [CheckoutController::class, 'placeGroup'])->whereNumber('checkoutId')->whereNumber('groupId');
        Route::get('/{checkoutId}', [CheckoutController::class, 'show'])->whereNumber('checkoutId');
    });

    Route::prefix('orders')->group(function () {
        Route::get('/', [CustomerOrderController::class, 'index']);
        Route::get('/returns', [OrderReturnController::class, 'index']);
        Route::get('/returns/{id}', [OrderReturnController::class, 'show']);
        Route::post('/{orderId}/returns', [OrderReturnController::class, 'store',]);
        Route::post('/{id}/quantity-decisions', [CustomerOrderController::class, 'resolveQuantityDecisions',]);
        Route::get('/{id}', [CustomerOrderController::class, 'show']);
        
    });
    Route::prefix('notifications')->group(function () {
        Route::get('/', [NotificationController::class, 'index']);
        Route::patch('/{id}/read', [NotificationController::class, 'markAsRead']);
        Route::patch('/read-all', [NotificationController::class, 'markAllAsRead']);
        Route::delete('/{id}', [NotificationController::class, 'destroy']);
    });

    // Review Routes
    Route::prefix('reviews')->group(function () {
        Route::get('/mine', [ReviewController::class, 'mine']);
        Route::post('/{reviewId}/like', [ReviewController::class, 'like'])->whereNumber('reviewId');
        Route::delete('/{reviewId}/like', [ReviewController::class, 'unlike'])->whereNumber('reviewId');
        Route::post('/{reviewId}/reports', [ReviewController::class, 'report'])->whereNumber('reviewId');
    });

    // Order Review Routes
    Route::post('/orders/{orderId}/reviews/shop',[ReviewController::class, 'storeShopReview'])->whereNumber('orderId');
    Route::post('/orders/{orderId}/items/{orderItemId}/reviews',[ReviewController::class, 'storeProductReview'])->whereNumber('orderId')->whereNumber('orderItemId');
    
});

// Cart Routes
Route::prefix('cart')->group(function () {
    Route::get('/', [CartController::class, 'index']);
    Route::post('/', [CartController::class, 'store']);
    Route::get('/count', [CartController::class, 'count']);
    Route::delete('/clear', [CartController::class, 'clear']);
    Route::put('/{id}', [CartController::class, 'update'])->whereNumber('id');
    Route::delete('/{id}', [CartController::class, 'destroy'])->whereNumber('id');

    Route::middleware(['auth:sanctum', 'customer.only'])->group(function () {
        Route::post('/sync', [CartController::class, 'sync']);
    });
});