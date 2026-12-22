<?php

use App\Http\Controllers\LoyaltyController;
use App\Http\Controllers\CustomerPortalController;
use App\Http\Controllers\NotificationRecoveryController;
use Illuminate\Support\Facades\Route;

Route::get('/', [CustomerPortalController::class, 'home'])->name('customer.home');
Route::get('/join', [CustomerPortalController::class, 'registrationForm'])->name('customer.register');
Route::post('/join', [CustomerPortalController::class, 'register'])->middleware('throttle:4,1')->name('customer.register.submit');
Route::get('/welcome/{accessToken}', [CustomerPortalController::class, 'welcome'])->middleware('throttle:30,1')->name('customer.welcome');
Route::get('/card/{accessToken}', [CustomerPortalController::class, 'card'])->middleware('throttle:60,1')->name('customer.card');
Route::get('/card/{accessToken}/status', [CustomerPortalController::class, 'cardStatus'])->middleware('throttle:120,1')->name('customer.card.status');
Route::get('/card/{accessToken}/wallet', [CustomerPortalController::class, 'wallet'])->middleware('throttle:10,1')->name('customer.wallet');
Route::get('/wifi', [CustomerPortalController::class, 'wifi'])->name('customer.wifi');
Route::get('/feedback', [CustomerPortalController::class, 'feedbackForm'])->name('customer.feedback');
Route::get('/card/{accessToken}/feedback', [CustomerPortalController::class, 'feedbackForm'])->middleware('throttle:60,1')->name('customer.card.feedback');
Route::post('/feedback', [CustomerPortalController::class, 'submitFeedback'])->middleware('throttle:5,10')->name('customer.feedback.submit');
Route::post('/card/{accessToken}/feedback', [CustomerPortalController::class, 'submitFeedback'])->middleware('throttle:5,10')->name('customer.card.feedback.submit');

Route::prefix('admin')->group(function () {
Route::middleware('guest')->group(function () {
    Route::get('/login', [LoyaltyController::class, 'loginForm'])->name('login');
    Route::post('/login', [LoyaltyController::class, 'login'])->middleware('throttle:5,1')->name('login.submit');
});
Route::middleware('auth')->group(function () {
    Route::post('/logout', [LoyaltyController::class, 'logout'])->name('logout');
    Route::middleware('role:admin')->group(function () {
        Route::get('/dashboard', [LoyaltyController::class, 'dashboard'])->name('dashboard');
        Route::get('/customers', [LoyaltyController::class, 'customers'])->name('customers');
        Route::get('/customers/{customer}', [LoyaltyController::class, 'customer'])->name('customers.show');
        Route::get('/activity', [LoyaltyController::class, 'activity'])->name('activity');
        Route::get('/settings', fn () => view('settings'))->name('settings');
        Route::get('/notifications/failed', [NotificationRecoveryController::class, 'index'])->name('notifications.failed');
        Route::post('/notifications/{notificationId}/retry', [NotificationRecoveryController::class, 'retry'])
            ->whereNumber('notificationId')
            ->middleware('throttle:10,1')
            ->name('notifications.retry');
        Route::post('/notifications/{notificationId}/resume', [NotificationRecoveryController::class, 'resumePending'])
            ->whereNumber('notificationId')
            ->middleware('throttle:10,1')
            ->name('notifications.resume');
    });

    Route::middleware('role:admin,staff')->group(function () {
        Route::get('/scanner', fn () => view('scanner'))->name('scanner');
        Route::get('/scan/{token}', [LoyaltyController::class, 'scan'])->middleware('throttle:120,1')->name('scan');
        Route::post('/customers/{customer}/stamp/pending', [LoyaltyController::class, 'prepareStamp'])->middleware('throttle:20,1')->name('stamp.pending');
        Route::post('/customers/{customer}/stamp/confirm', [LoyaltyController::class, 'confirmStamp'])->middleware('throttle:20,1')->name('stamp.confirm');
        Route::post('/customers/{customer}/stamp/cancel', [LoyaltyController::class, 'cancelPendingStamp'])->middleware('throttle:20,1')->name('stamp.cancel');
        Route::post('/customers/{customer}/stamp', [LoyaltyController::class, 'stamp'])->middleware('throttle:20,1')->name('stamp');
        Route::post('/customers/{customer}/redeem', [LoyaltyController::class, 'redeem'])->middleware('throttle:20,1')->name('redeem');
    });
});
});
