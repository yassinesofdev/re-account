<?php

use App\Http\Controllers\Api\Admin\AccountAdminController;
use App\Http\Controllers\Api\Admin\AuditAdminController;
use App\Http\Controllers\Api\Admin\AdminBillingController;
use App\Http\Controllers\Api\Admin\CouponAdminController;
use App\Http\Controllers\Api\Admin\CreditAdminController;
use App\Http\Controllers\Api\Admin\OrgAdminController;
use App\Http\Controllers\Api\Admin\PlanAdminController;
use App\Http\Controllers\Api\Admin\ProductAdminController;
use App\Http\Controllers\Api\Admin\SecurityAdminController;
use App\Http\Controllers\Api\Admin\TaxAdminController;
use App\Http\Controllers\Api\Admin\UserAdminController;
use Illuminate\Support\Facades\Route;

// Mounted at /api/admin by bootstrap/app.php, behind auth:sanctum + superadmin.
// This file is the entire "company admin" API surface — everything a future
// standalone admin service would need to take with it.

// Audit log (append-only, every admin write): .project/plans/admin-accounts.md
Route::get('audit', [AuditAdminController::class, 'index']);
Route::get('audit/actions', [AuditAdminController::class, 'actions']);

Route::get('users', [UserAdminController::class, 'index']);
Route::put('users/{user}/password', [UserAdminController::class, 'setPassword']);
Route::get('orgs', [OrgAdminController::class, 'index']);

// User / org detail + account actions (admin-accounts.md). Subscriptions/invoices: billing endpoints.
Route::get('users/{user}', [AccountAdminController::class, 'showUser']);
Route::post('users/{user}/suspend', [AccountAdminController::class, 'suspendUser']);
Route::post('users/{user}/reactivate', [AccountAdminController::class, 'reactivateUser']);
Route::post('users/{user}/sign-out-all', [AccountAdminController::class, 'signOutAll']);
Route::post('users/{user}/verification/resend', [AccountAdminController::class, 'resendVerification']);
Route::post('users/{user}/verification/mark-verified', [AccountAdminController::class, 'markVerified']);
Route::get('orgs/{org}', [AccountAdminController::class, 'showOrg']);
Route::post('orgs/{org}/suspend', [AccountAdminController::class, 'suspendOrg']);
Route::post('orgs/{org}/reactivate', [AccountAdminController::class, 'reactivateOrg']);

Route::get('products', [ProductAdminController::class, 'index']);
Route::post('products', [ProductAdminController::class, 'store']);
Route::get('products/{product}', [ProductAdminController::class, 'show']);
Route::post('products/{product}/stripe-sync', [ProductAdminController::class, 'stripeSync']);
Route::put('products/{product}', [ProductAdminController::class, 'update']);
Route::delete('products/{product}', [ProductAdminController::class, 'destroy']);
Route::get('products/{product}/plans', [PlanAdminController::class, 'forProduct']);

Route::get('plans', [PlanAdminController::class, 'index']);
Route::post('plans', [PlanAdminController::class, 'store']);
Route::put('plans/{plan}', [PlanAdminController::class, 'update']);
Route::post('plans/{plan}/stripe-sync', [PlanAdminController::class, 'stripeSync']);
Route::delete('plans/{plan}', [PlanAdminController::class, 'destroy']);

// Credits (.project/plans/credits.md): settings, credits per plan, read-only wallets + ledger.
// Coupons (our DB is the master copy; Sync pushes Coupon + Promotion code to Stripe).
Route::get('coupons', [CouponAdminController::class, 'index']);
Route::post('coupons', [CouponAdminController::class, 'store']);
Route::put('coupons/{coupon}', [CouponAdminController::class, 'update']);
Route::delete('coupons/{coupon}', [CouponAdminController::class, 'destroy']);
Route::post('coupons/{coupon}/stripe-sync', [CouponAdminController::class, 'stripeSync']);
Route::post('users/{user}/coupon', [CouponAdminController::class, 'applyToUser']);
Route::post('orgs/{org}/coupon', [CouponAdminController::class, 'applyToOrg']);
Route::put('users/{user}/label', [CouponAdminController::class, 'labelUser']);
Route::put('orgs/{org}/label', [CouponAdminController::class, 'labelOrg']);

// Admin → user/org detail: billing, invoices, plan change, cancel (.project/plans/admin-accounts.md).
Route::get('users/{user}/billing', [AdminBillingController::class, 'userBilling']);
Route::get('orgs/{org}/billing', [AdminBillingController::class, 'orgBilling']);
Route::get('users/{user}/invoices', [AdminBillingController::class, 'userInvoices']);
Route::get('orgs/{org}/invoices', [AdminBillingController::class, 'orgInvoices']);
Route::put('users/{user}/subscription', [AdminBillingController::class, 'userChange']);
Route::put('orgs/{org}/subscription', [AdminBillingController::class, 'orgChange']);
Route::post('users/{user}/subscription/cancel', [AdminBillingController::class, 'userCancel']);
Route::post('orgs/{org}/subscription/cancel', [AdminBillingController::class, 'orgCancel']);

// VAT (Admin → Tax), synced to a Stripe Tax Rate on save.
Route::get('billing/tax', [TaxAdminController::class, 'show']);
Route::put('billing/tax', [TaxAdminController::class, 'update']);

// Sign-in sessions (Admin → Security): .project/plans/single-session.md
Route::get('security', [SecurityAdminController::class, 'show']);
Route::put('security', [SecurityAdminController::class, 'update']);

Route::get('credits/settings', [CreditAdminController::class, 'settings']);
Route::put('credits/settings', [CreditAdminController::class, 'updateSettings']);
Route::get('credits/plans', [CreditAdminController::class, 'plans']);
Route::put('credits/plans/{plan}', [CreditAdminController::class, 'updatePlan']);
Route::get('credits/wallets', [CreditAdminController::class, 'wallets']);
Route::get('credits/orgs/{org}', [CreditAdminController::class, 'org']);
Route::get('credits/users/{user}', [CreditAdminController::class, 'user']);
Route::post('credits/adjust', [CreditAdminController::class, 'adjust']);
