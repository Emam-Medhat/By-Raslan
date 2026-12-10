<?php

use App\Modules\Orders\Http\Controllers\DeliveryAreaController;
use App\Modules\Orders\Http\Controllers\DriverController;
use App\Modules\Orders\Http\Controllers\OrderCollectionController;
use App\Modules\Orders\Http\Controllers\OrderController;
use App\Modules\Orders\Http\Controllers\PublicOrderController;
use App\Modules\Orders\Http\Controllers\ReservationController;
use App\Modules\Orders\Http\Controllers\ShopController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'active', 'nav.access'])->group(function () {
    // Delivery areas management
    Route::middleware('perm:settings.edit')->group(function () {
        Route::get('/delivery-areas', [DeliveryAreaController::class, 'index'])->name('delivery-areas.index');
        Route::get('/delivery-areas/create', [DeliveryAreaController::class, 'create'])->name('delivery-areas.create');
        Route::post('/delivery-areas', [DeliveryAreaController::class, 'store'])->name('delivery-areas.store');
        Route::get('/delivery-areas/{deliveryArea}/edit', [DeliveryAreaController::class, 'edit'])->name('delivery-areas.edit');
        Route::put('/delivery-areas/{deliveryArea}', [DeliveryAreaController::class, 'update'])->name('delivery-areas.update');
        Route::post('/delivery-areas/{deliveryArea}/toggle', [DeliveryAreaController::class, 'toggle'])->name('delivery-areas.toggle');
        Route::delete('/delivery-areas/{deliveryArea}', [DeliveryAreaController::class, 'destroy'])->name('delivery-areas.destroy');
    });

    Route::get('/orders', [OrderController::class, 'index'])->middleware('perm:orders.handle')->name('orders.index');

    Route::middleware('perm:orders.handle')->group(function () {
        Route::get('/orders/create', [OrderController::class, 'create'])->name('orders.create');
        Route::post('/orders', [OrderController::class, 'store'])->name('orders.store');

        Route::get('/drivers', [DriverController::class, 'index'])->name('drivers.index');
        Route::get('/drivers/create', [DriverController::class, 'create'])->name('drivers.create');
        Route::post('/drivers', [DriverController::class, 'store'])->name('drivers.store');

        // Reservations - static routes before /{reservation}
        Route::get('/reservations', [ReservationController::class, 'index'])->name('reservations.index');
        Route::get('/reservations/create', [ReservationController::class, 'create'])->name('reservations.create');
        Route::post('/reservations', [ReservationController::class, 'store'])->name('reservations.store');
        Route::get('/reports/factory-reservations', [ReservationController::class, 'factoryReport'])->name('reports.factory-reservations');
        Route::get('/reservations/{reservation}', [ReservationController::class, 'show'])->name('reservations.show');
        Route::get('/reservations/{reservation}/edit', [ReservationController::class, 'edit'])->name('reservations.edit');
        Route::put('/reservations/{reservation}', [ReservationController::class, 'update'])->name('reservations.update');
        Route::post('/reservations/{reservation}/confirm', [ReservationController::class, 'confirm'])->name('reservations.confirm');
        Route::post('/reservations/{reservation}/convert', [ReservationController::class, 'convert'])->name('reservations.convert');
        Route::post('/reservations/{reservation}/cancel', [ReservationController::class, 'cancel'])->name('reservations.cancel');

        Route::get('/orders/{order}', [OrderController::class, 'show'])->name('orders.show');
        Route::post('/orders/{order}/status', [OrderController::class, 'status'])->name('orders.status');
        Route::post('/orders/{order}/scan', [OrderController::class, 'scan'])->name('orders.scan');
        Route::post('/orders/{order}/unscan', [OrderController::class, 'unscan'])->name('orders.unscan');
        Route::post('/orders/{order}/receive', [OrderController::class, 'receive'])->name('orders.receive');
        Route::post('/orders/{order}/deliver', [OrderController::class, 'deliver'])->name('orders.deliver');
        Route::get('/order-collections', [OrderCollectionController::class, 'index'])->name('orders.collections');
        Route::post('/orders/{order}/collect', [OrderCollectionController::class, 'store'])->name('orders.collect');
    });
});

// Public customer API (no auth; CSRF excluded for /api/*).
Route::prefix('api')->group(function () {
    Route::get('/branches', [PublicOrderController::class, 'branches']);
    Route::get('/menu', [PublicOrderController::class, 'menu']);
    Route::post('/orders', [PublicOrderController::class, 'place']);
    Route::get('/track/{token}', [PublicOrderController::class, 'track']);
    Route::post('/push-token', [PublicOrderController::class, 'pushToken']);
});
Route::prefix('api/app')->group(function () {
    Route::get('/config', [PublicOrderController::class, 'appConfig']);
    Route::get('/menu', [PublicOrderController::class, 'appMenu']);
    Route::post('/place-order', [PublicOrderController::class, 'appPlaceOrder']);
    Route::get('/track', [PublicOrderController::class, 'appTrack']);
});
Route::prefix('api/v1')->group(function () {
    Route::post('/auth/register-push', [PublicOrderController::class, 'rpcRegisterPush']);
    Route::get('/app-config', [PublicOrderController::class, 'rpcAppConfig']);
    Route::get('/app-menu', [PublicOrderController::class, 'rpcAppMenu']);
    Route::get('/app-track-order', [PublicOrderController::class, 'rpcTrackOrder']);
    // No sanctum in this project; customer auth is handled via bearer token inside controller.
    Route::post('/app-place-order', [PublicOrderController::class, 'rpcAppPlaceOrder']);
    Route::get('/app-me', [PublicOrderController::class, 'rpcAppMe']);
    Route::post('/app-save-name', [PublicOrderController::class, 'rpcSaveName']);
    Route::post('/app-save-address', [PublicOrderController::class, 'rpcSaveAddress']);
    Route::post('/app-remove-address', [PublicOrderController::class, 'rpcRemoveAddress']);
    Route::get('/app-my-orders', [PublicOrderController::class, 'rpcMyOrders']);
    Route::post('/app-request-delete', [PublicOrderController::class, 'rpcRequestDelete']);
    Route::post('/app-test-login', [PublicOrderController::class, 'rpcTestLogin']);
});

// Mobile app API (Supabase-compatible RPC shape) used by Expo apps.
Route::prefix('api')->group(function () {
    Route::post('/rpc/app_config', [PublicOrderController::class, 'rpcAppConfig']);
    Route::post('/rpc/app_menu', [PublicOrderController::class, 'rpcAppMenu']);
    Route::post('/rpc/track_order', [PublicOrderController::class, 'rpcTrackOrder']);
    Route::post('/rpc/app_register_push', [PublicOrderController::class, 'rpcRegisterPush']);
    Route::post('/rpc/app_place_order', [PublicOrderController::class, 'rpcAppPlaceOrder']);
    Route::post('/rpc/app_test_login', [PublicOrderController::class, 'rpcTestLogin']);
    Route::post('/rpc/app_me', [PublicOrderController::class, 'rpcAppMe']);
    Route::post('/rpc/app_save_name', [PublicOrderController::class, 'rpcSaveName']);
    Route::post('/rpc/app_save_address', [PublicOrderController::class, 'rpcSaveAddress']);
    Route::post('/rpc/app_remove_address', [PublicOrderController::class, 'rpcRemoveAddress']);
    Route::post('/rpc/app_my_orders', [PublicOrderController::class, 'rpcMyOrders']);
    Route::post('/rpc/app_request_delete', [PublicOrderController::class, 'rpcRequestDelete']);

    Route::post('/auth/send-otp', [\App\Modules\Orders\Http\Controllers\MobileAuthController::class, 'sendOtp']);
    Route::post('/auth/verify-otp', [\App\Modules\Orders\Http\Controllers\MobileAuthController::class, 'verifyOtp']);
    Route::post('/auth/anonymous', [\App\Modules\Orders\Http\Controllers\MobileAuthController::class, 'anonymous']);
    Route::post('/auth/logout', [\App\Modules\Orders\Http\Controllers\MobileAuthController::class, 'logout']);
    Route::get('/auth/session', [\App\Modules\Orders\Http\Controllers\MobileAuthController::class, 'session']);
});

// Public storefront
Route::get('/shop', [ShopController::class, 'show'])->name('shop.show');
Route::get('/shop/track/{token}', [ShopController::class, 'track'])->name('shop.track');
Route::get('/shop/embed.js', [ShopController::class, 'embed'])->name('shop.embed');
