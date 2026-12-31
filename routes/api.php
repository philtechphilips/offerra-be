<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CVController;
use App\Http\Controllers\CvTailoringController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\DraftController;
use App\Http\Controllers\GoogleAuthController;
use App\Http\Controllers\GuestSignController;
use App\Http\Controllers\JobApplicationController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PlanController;
use App\Http\Controllers\PublicProfileController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\VerifyEmailController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::middleware('throttle:webhooks')->group(function () {
    Route::post('/webhooks/paystack', [PaymentController::class, 'handlePaystackWebhook']);
    Route::post('/webhooks/polar', [PaymentController::class, 'handlePolarWebhook']);
});

Route::get('/cron/run', function (Request $request) {
    $secret = (string) $request->query('secret');
    $expected = (string) config('app.cron_secret');
    if ($expected === '' || ! hash_equals($expected, $secret)) {
        return response()->json(['message' => 'Unauthorized'], 401);
    }

    try {
        \Illuminate\Support\Facades\Artisan::call('schedule:run');
        $output = \Illuminate\Support\Facades\Artisan::output();

        return response()->json([
            'message' => 'Cron job executed successfully',
            'output' => $output,
        ]);
    } catch (\Exception $e) {
        \Illuminate\Support\Facades\Log::error('Cron run failed', ['error' => $e->getMessage()]);

        return response()->json([
            'message' => 'Something went wrong.',
            'error_code' => 'SERVER_ERROR',
        ], 500);
    }
});

Route::middleware('throttle:auth')->group(function () {
    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/login', [AuthController::class, 'login']);
    Route::post('/forgot-password', [AuthController::class, 'forgotPassword']);
    Route::post('/reset-password', [AuthController::class, 'resetPassword'])->name('password.reset');
});

Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth:sanctum');

Route::middleware('throttle:public')->group(function () {
    Route::get('/auth/google/callback', [GoogleAuthController::class, 'callback'])->name('google.callback');
    Route::post('/contact', \App\Http\Controllers\ContactController::class);
    Route::get('/settings/billing-status', [SettingsController::class, 'billingStatus']);
});

Route::get('/email/verify/{id}/{hash}', [VerifyEmailController::class, 'verify'])
    ->middleware(['signed'])
    ->name('verification.verify');

Route::post('/email/verification-notification', [VerifyEmailController::class, 'resend'])
    ->middleware(['auth:sanctum', 'throttle:6,1'])
    ->name('verification.send');

Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
    Route::get('/user', function (Request $request) {
        return $request->user()->load(['googleAccount', 'plan']);
    });

    Route::get('/auth/google/redirect', [GoogleAuthController::class, 'redirect']);
    Route::post('/auth/google/sync', [GoogleAuthController::class, 'sync']);
    Route::post('/auth/google/disconnect', [GoogleAuthController::class, 'disconnect']);

    Route::get('/jobs', [JobApplicationController::class, 'index']);
    Route::get('/jobs/stats', [JobApplicationController::class, 'stats']);
    Route::post('/jobs', [JobApplicationController::class, 'store']);
    Route::post('/jobs/detect', [JobApplicationController::class, 'detect'])->middleware('throttle:ai');
    Route::get('/jobs/{id}', [JobApplicationController::class, 'show']);
    Route::put('/jobs/{id}', [JobApplicationController::class, 'update']);
    Route::delete('/jobs/{id}', [JobApplicationController::class, 'destroy']);

    // CV & Autofill
    Route::post('/cv/upload', [CVController::class, 'upload']);
    Route::get('/cv', [CVController::class, 'show']);
    Route::post('/cv/save-optimized', [CVController::class, 'storeRefactored']);
    Route::delete('/cv/{id}', [CVController::class, 'destroy']);
    Route::put('/cv/{id}/activate', [CVController::class, 'activate']);
    Route::put('/cv/{id}', [CVController::class, 'update']);

    // Tailoring a CV to a job
    Route::get('/cv/tailorings', [CvTailoringController::class, 'index']);
    Route::get('/cv/tailorings/{id}', [CvTailoringController::class, 'show']);
    Route::put('/cv/tailorings/{id}', [CvTailoringController::class, 'update']);
    Route::post('/cv/tailorings/{id}/save', [CvTailoringController::class, 'save']);
    Route::delete('/cv/tailorings/{id}', [CvTailoringController::class, 'destroy']);

    // Letters, proposals and practice guides
    Route::get('/drafts', [DraftController::class, 'index']);
    Route::get('/drafts/{id}', [DraftController::class, 'show']);
    Route::put('/drafts/{id}', [DraftController::class, 'update']);
    Route::delete('/drafts/{id}', [DraftController::class, 'destroy']);

    // CV — AI-powered (stricter throttle for paid LLM calls)
    Route::middleware('throttle:ai')->group(function () {
        Route::post('/cv/tailor', [CvTailoringController::class, 'store']);
        Route::post('/cv/{id}/reparse', [CVController::class, 'reparse']);
        Route::post('/cv/autofill', [CVController::class, 'autofill']);
        Route::post('/cv/match-score', [CVController::class, 'matchScore']);
        Route::post('/cv/generate-bios', [CVController::class, 'generateBios']);
        Route::post('/cv/refactor', [CVController::class, 'refactorResume']);
        Route::post('/cv/proposal', [CVController::class, 'generateProposal']);
        Route::post('/cv/interview-prep', [CVController::class, 'generateInterviewPrep']);
        Route::post('/cv/cover-letter', [CVController::class, 'generateCoverLetter']);
    });

    // Payments
    Route::post('/payments/initiate', [PaymentController::class, 'initiate'])->middleware('idempotent');

    // Public Profile Settings
    Route::put('/profile/settings', [PublicProfileController::class, 'updateSettings']);
    Route::post('/profile/deduce', [PublicProfileController::class, 'deduceFromCV'])->middleware('throttle:ai');
    Route::get('/profile/check-username', [PublicProfileController::class, 'checkUsername']);

    // User Profile Settings
    Route::put('/user/settings', [UserController::class, 'updateSettings']);
    Route::get('/user/transactions', [UserController::class, 'transactions']);
    Route::get('/user/credit-logs', [UserController::class, 'creditLogs']);
    Route::get('/user/usage', [UserController::class, 'usage']);
    Route::delete('/user', [UserController::class, 'deleteAccount']);

    // Notifications
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::put('/notifications/{id}/read', [NotificationController::class, 'markAsRead']);
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllAsRead']);
    Route::delete('/notifications/{id}', [NotificationController::class, 'destroy']);

    // DocSign / Document Management
    Route::get('/documents', [DocumentController::class, 'index']);
    Route::get('/documents/field-suggestions', [DocumentController::class, 'getFieldSuggestions']);
    Route::post('/documents/upload', [DocumentController::class, 'upload']);
    Route::get('/documents/{id}/download', [DocumentController::class, 'download']);
    Route::get('/documents/{id}', [DocumentController::class, 'show']);
    Route::delete('/documents/{id}', [DocumentController::class, 'destroy']);
    Route::post('/documents/{id}/share-anonymous', [DocumentController::class, 'shareAnonymous']);
    Route::post('/documents/{id}/save-signed', [DocumentController::class, 'saveSigned']);
    Route::post('/documents/clear-memory', [DocumentController::class, 'clearMemory']);
    Route::post('/documents/intelligent-autofill', [DocumentController::class, 'intelligentAutofill'])->middleware('throttle:ai');

    // Signatures
    Route::get('/signatures', [DocumentController::class, 'getSignatures']);
    Route::post('/signatures', [DocumentController::class, 'saveSignature']);
    Route::delete('/signatures/{id}', [DocumentController::class, 'deleteSignature']);

});

// Public Profiles (no auth)
Route::middleware('throttle:public')->group(function () {
    Route::get('/u/{username}', [PublicProfileController::class, 'show']);

    // Plan Public Access
    Route::get('/plans', [PlanController::class, 'index']);

    // Guest document signing (DocSign share links)
    Route::get('/sign/{token}', [GuestSignController::class, 'show']);
    Route::get('/sign/{token}/file', [GuestSignController::class, 'file'])->name('sign.file');
    Route::post('/sign/{token}', [GuestSignController::class, 'sign']);
});

// Admin Dedicated Routes
Route::middleware(['auth:sanctum', 'role:admin', 'throttle:api'])->prefix('admin')->group(function () {
    Route::get('/stats', [AdminController::class, 'stats']);
    Route::get('/users', [AdminController::class, 'users']);
    Route::put('/users/{id}/role', [AdminController::class, 'updateUserRole']);
    Route::post('/users/{id}/credits', [AdminController::class, 'updateCredits']);
    Route::get('/users/{id}/activity', [AdminController::class, 'userActivity']);
    Route::delete('/users/{id}', [AdminController::class, 'deleteUser']);

    Route::get('/transactions', [AdminController::class, 'transactions']);

    // Admin Billing (Plan) Management
    Route::get('/plans', [PlanController::class, 'adminIndex']);
    Route::post('/plans', [PlanController::class, 'store']);
    Route::put('/plans/{id}', [PlanController::class, 'update']);
    Route::delete('/plans/{id}', [PlanController::class, 'destroy']);

    // System Settings management
    Route::get('/settings', [SettingsController::class, 'index']);
    Route::put('/settings', [SettingsController::class, 'update']);
});
