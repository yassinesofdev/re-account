<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BillingController;
use App\Http\Controllers\Api\BrandController;
use App\Http\Controllers\Api\CouponController;
use App\Http\Controllers\Api\CreditsController;
use App\Http\Controllers\Api\OrgController;
use App\Http\Controllers\Api\OrgInviteController;
use App\Http\Controllers\Api\OrgMemberController;
use App\Http\Controllers\Api\OrgSubscriptionController;
use App\Http\Controllers\Api\PlanController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\ProductBrandController;
use App\Http\Controllers\Api\ProductCreditsController;
use App\Http\Controllers\Api\ProductMembersController;
use App\Http\Controllers\Api\ProductOrgController;
use App\Http\Controllers\Api\ProductPlacesController;
use App\Http\Controllers\Api\ProductSessionStatusController;
use App\Http\Controllers\Api\ProductUserStatusController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\ProfileSubscriptionController;
use App\Http\Controllers\Api\StoreController;
use App\Http\Controllers\Api\StripeWebhookController;
use App\Http\Controllers\Api\TokenController;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')->group(function () {
    // Rate limits: App\Providers\RateLimitServiceProvider, values in config/security.php.
    Route::post('register', [AuthController::class, 'register'])->middleware('throttle:register');
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::get('handoff', [AuthController::class, 'handoff'])->middleware('throttle:handoff');
    // Hosts the login page may send people back to (?next=): product callback origins.
    Route::get('redirect-origins', [AuthController::class, 'redirectOrigins'])->middleware('throttle:handoff');
    Route::post('verify-email/{token}', [AuthController::class, 'verifyEmail'])->middleware('throttle:verify-email');
    Route::post('forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:forgot-password');
    Route::post('reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:reset-password');

    Route::middleware(['auth:sanctum', 'login.session'])->group(function () {
        Route::post('logout', [AuthController::class, 'logout']);
        Route::get('me', [AuthController::class, 'me']);
        Route::post('resend-verification', [AuthController::class, 'resendVerification'])->middleware('throttle:resend-verification');
        Route::post('handoff/complete', [AuthController::class, 'handoffComplete']);
        Route::get('handoff/places', [AuthController::class, 'handoffPlaces']);
    });
});

Route::post('verify-token', [TokenController::class, 'verify'])->middleware('throttle:verify-token');

// Product server-to-server (guarded by X-Product-Secret, not Sanctum).
Route::post('product/user-status', [ProductUserStatusController::class, 'show'])->middleware('throttle:product-api');
// Is a sign-in (`sid`) still active? Products re-check it, cached (.project/plans/single-session.md).
Route::post('product/session-status', [ProductSessionStatusController::class, 'show'])->middleware('throttle:product-api');
// Places + log out everywhere (sign-in redesign 2026-11-29).
Route::post('product/places', [ProductPlacesController::class, 'places'])->middleware('throttle:product-api');
Route::post('product/logout', [ProductPlacesController::class, 'logout'])->middleware('throttle:product-api');
// Tenant lookup for <org-slug>.<domain> hosts (404 for reserved names and unknown orgs).
Route::get('product/orgs/{slug}', [ProductOrgController::class, 'show'])->middleware('throttle:product-api');
// Products with their own roles: seat holders + one-off import of pre-move roles (app-roles plan).
Route::get('product/orgs/{org}/members', [ProductMembersController::class, 'members'])->middleware('throttle:product-api');
Route::get('product/legacy-roles', [ProductMembersController::class, 'legacyRoles'])->middleware('throttle:product-api');
// Brand kit for the user's current place (org or personal): products render with it.
Route::get('product/brand', [ProductBrandController::class, 'show'])->middleware('throttle:product-api');

// Credits + product settings (X-Product-Secret): .project/plans/credits.md
Route::get('product/settings', [ProductCreditsController::class, 'settings'])->middleware('throttle:product-api');
Route::get('product/credits/balance', [ProductCreditsController::class, 'balance'])->middleware('throttle:product-api');
Route::post('product/credits/usage', [ProductCreditsController::class, 'usage'])->middleware('throttle:product-api');
Route::post('product/credits/request', [ProductCreditsController::class, 'request'])->middleware('throttle:product-api');

// Public; verified by the Stripe-Signature header (CSRF-exempt in bootstrap/app.php).
Route::post('stripe/webhook', [StripeWebhookController::class, 'handle']);

Route::middleware(['auth:sanctum', 'login.session'])->group(function () {
    Route::get('products', [ProductController::class, 'index']);
    Route::get('plans', [PlanController::class, 'index']);

    Route::put('profile', [ProfileController::class, 'update']);
    // Brand kit (personal; the org brand is part of the org settings).
    Route::get('brand/fonts', [BrandController::class, 'fonts']);
    Route::get('profile/brand', [BrandController::class, 'show']);
    Route::put('profile/brand', [BrandController::class, 'update']);
    Route::post('profile/brand/logo', [BrandController::class, 'uploadLogo']);
    Route::delete('profile/brand/logo', [BrandController::class, 'deleteLogo']);
    Route::get('profile/credits', [CreditsController::class, 'profile']);
    Route::put('profile/credits/settings', [CreditsController::class, 'updateProfileSettings']);
    Route::post('profile/credits/checkout', [CreditsController::class, 'profileCheckout']);
    Route::get('credits/packs', [CreditsController::class, 'packs']);
    Route::get('credits/checkout-sessions/{id}', [CreditsController::class, 'checkoutSession']);
    Route::post('profile/avatar', [ProfileController::class, 'uploadAvatar']);
    // Personal-context store: every product + the user's personal subscription to it.
    Route::get('store', [StoreController::class, 'index']);
    Route::post('coupons/check', [CouponController::class, 'check'])->middleware('throttle:30,1');
    Route::get('profile/subscription', [ProfileSubscriptionController::class, 'show']);
    Route::put('profile/subscription', [ProfileSubscriptionController::class, 'update']);
    Route::post('profile/billing/portal', [BillingController::class, 'profilePortal']);

    Route::get('billing/checkout-sessions/{sessionId}', [BillingController::class, 'checkoutSession']);

    Route::get('orgs', [OrgController::class, 'index']);
    Route::post('orgs', [OrgController::class, 'store']);
    // Before orgs/{slug}. Typed live in the create-org form, debounced.
    Route::get('orgs/slug-availability', [OrgController::class, 'slugAvailability'])->middleware('throttle:60,1');
    Route::get('orgs/{slug}', [OrgController::class, 'show']);
    Route::get('orgs/{slug}/credits', [CreditsController::class, 'org']);
    Route::post('orgs/{slug}/credits/checkout', [CreditsController::class, 'orgCheckout']);
    Route::put('orgs/{slug}/credits/limits/{userId}', [CreditsController::class, 'setLimit']);
    Route::put('orgs/{slug}/credits/settings', [CreditsController::class, 'updateSettings']);
    Route::put('orgs/{slug}', [OrgController::class, 'update']);
    Route::delete('orgs/{slug}', [OrgController::class, 'destroy']);
    Route::post('orgs/{slug}/logo', [OrgController::class, 'uploadLogo']);
    Route::post('orgs/{slug}/leave', [OrgMemberController::class, 'leave']);

    Route::get('orgs/{slug}/members', [OrgMemberController::class, 'index']);
    Route::delete('orgs/{slug}/members/{userId}', [OrgMemberController::class, 'destroy']);
    Route::put('orgs/{slug}/members/{userId}/role', [OrgMemberController::class, 'updateRole']);
    Route::put('orgs/{slug}/members/{userId}/products', [OrgMemberController::class, 'updateProducts']);
    Route::get('orgs/{slug}/seats', [OrgMemberController::class, 'seats']);

    Route::get('orgs/{slug}/subscription', [OrgSubscriptionController::class, 'show']);
    Route::put('orgs/{slug}/subscription', [OrgSubscriptionController::class, 'update']);
    Route::post('orgs/{slug}/subscription/preview', [OrgSubscriptionController::class, 'preview']);
    Route::post('orgs/{slug}/billing/portal', [BillingController::class, 'orgPortal']);

    Route::get('orgs/{slug}/invites', [OrgInviteController::class, 'index']);
    Route::post('orgs/{slug}/invites', [OrgInviteController::class, 'store']);
    Route::delete('orgs/{slug}/invites/{id}', [OrgInviteController::class, 'destroy']);

    Route::get('invites/{token}', [OrgInviteController::class, 'show']);
    Route::post('invites/{token}/accept', [OrgInviteController::class, 'accept']);
});

// The /api/admin/* surface is registered separately in bootstrap/app.php
// (routes/admin.php) so it stays a clean, liftable boundary.
