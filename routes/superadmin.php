<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Admin\AdminManagementController;
use App\Http\Controllers\Admin\PayoutRequestController;
use App\Http\Controllers\Admin\CategoryRequestController;
use App\Http\Controllers\Admin\CategoryController;
use App\Http\Controllers\Admin\ProductController;
use App\Http\Controllers\Admin\BrandController;
use App\Http\Controllers\Admin\FulfillmentController;
use App\Http\Controllers\Admin\DeliveryController;
use App\Http\Controllers\Admin\ShopController;
use App\Http\Controllers\Admin\PaymentRefundController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\Admin\ReviewModerationController;

Route::middleware(['auth:admin', 'super_admin'])->group(function () {
    Route::get('/super/dashboard', [AdminDashboardController::class, 'superIndex']);
    Route::get('/list', [AdminManagementController::class, 'index'])->name('admin.index');
    Route::get('/kyc/view/{id}/{type}', [AdminManagementController::class, 'viewDocument'])->name('admin.kyc.view');
    Route::post('/kyc/change-status/{id}', [AdminManagementController::class, 'changeKycStatus'])->name('admin.kyc.status');
    Route::post('/change-status/{id}', [AdminManagementController::class, 'changeStatus']);
    Route::delete('/delete/{id}', [AdminManagementController::class, 'deleteAdmin'])->name('admin.delete');
    Route::delete('/force-delete/{id}', [AdminManagementController::class, 'forceDeleteAdmin']);
    Route::post('/restore/{id}', [AdminManagementController::class, 'restoreAdmin']);
    Route::patch('/business-authorization/{id}', [AdminManagementController::class,'changeBusinessAuthorization']);


    Route::patch('/payout-requests/{id}/status', [PayoutRequestController::class, 'updateStatus']);
    Route::get('/payouts', [PayoutRequestController::class, 'index']);
    Route::prefix('refunds')->group(function () {
        Route::get('/', [PaymentRefundController::class, 'index']);
        Route::get('/{id}', [PaymentRefundController::class, 'show']);
        Route::patch('/{id}/status', [PaymentRefundController::class, 'updateStatus']);
    }); 

    Route::prefix('category-requests')->group(function () {
        Route::get('/', [CategoryRequestController::class, 'index'])->name('admin.category-requests.index');
        Route::post('/approve/{id}', [CategoryRequestController::class, 'approve'])->name('admin.category-requests.approve');
        Route::post('/reject/{id}', [CategoryRequestController::class, 'reject'])->name('admin.category-requests.reject');
    });

    Route::prefix('categories')->group(function () {
        Route::get('/', [CategoryController::class, 'index']);
        Route::post('/', [CategoryController::class, 'store']);
        Route::get('/{category}', [CategoryController::class, 'show']);
        Route::match(['put', 'post'], '/{category}', [CategoryController::class, 'update']);
        Route::delete('/{category}', [CategoryController::class, 'destroy']);
    });
    Route::patch('/shops/{id}/status', [ShopController::class, 'updateStatus']);
    Route::prefix('products')->group(function () {
        Route::post('/store', [ProductController::class, 'store']);
        Route::put('/global/{product_id}', [ProductController::class, 'updateGlobalProduct']);
        Route::post('/global/image/{product_id}', [ProductController::class, 'updateCatalogImage']);
        Route::delete('/global/{product_id}', [ProductController::class, 'deleteGlobalProduct']);
    });
    Route::prefix('brands')->group(function () {
        Route::get('/', [BrandController::class, 'index']);
        Route::post('/', [BrandController::class, 'store']);
        Route::get('/{brand}', [BrandController::class, 'show']);
        Route::match(['put', 'post'], '/{brand}', [BrandController::class, 'update']);
        Route::delete('/{brand}', [BrandController::class, 'destroy']);
    });
    Route::prefix('deliveries')->group(function () {
        Route::get('/', [DeliveryController::class, 'index']);
        Route::post('/{id}/returned-to-shop', [DeliveryController::class, 'confirmReturnedToShop']);
        Route::get('/{id}', [DeliveryController::class, 'show']);
        Route::patch('/{id}/status', [DeliveryController::class, 'updateStatus']);
        Route::post('/{id}/verify-otp', [DeliveryController::class, 'verifyOtp']);
        Route::post('/{id}/failed-attempt', [DeliveryController::class, 'failedAttempt']);
        Route::post('/{id}/regenerate-otp', [DeliveryController::class, 'regenerateOtp']);
    });
    Route::post('/orders/{id}/items/{itemId}/cancellation-decision', [FulfillmentController::class, 'decideCancellation']);
    Route::prefix('returns')->group(function () {
        Route::post('/{returnId}/decision', [FulfillmentController::class, 'platformDecideReturn']);
        Route::post('/{returnId}/collected', [FulfillmentController::class, 'markReturnCollected']);
        Route::post('/{returnId}/inspection', [FulfillmentController::class, 'inspectReturn']);
    });
    Route::prefix('notifications')->group(function () {
        Route::get('/', [NotificationController::class, 'index']);
        Route::patch('/{id}/read', [NotificationController::class, 'markAsRead']);
        Route::patch('/read-all', [NotificationController::class, 'markAllAsRead']);
        Route::delete('/{id}', [NotificationController::class, 'destroy']);
    });
    // Review Moderation
    Route::prefix('reviews')->group(function () {
        Route::get('/', [ReviewModerationController::class, 'index']);
        Route::get('/reports', [ReviewModerationController::class, 'reports']);
        Route::patch('/reports/{reportId}',[ReviewModerationController::class, 'updateReport'])->whereNumber('reportId');
        Route::get('/{reviewId}',[ReviewModerationController::class, 'show'])->whereNumber('reviewId');
        Route::patch('/{reviewId}/status',[ReviewModerationController::class, 'updateStatus'])->whereNumber('reviewId');
    });
});