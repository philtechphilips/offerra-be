<?php

use App\Models\JobApplication;
use App\Models\User;
use App\Services\GmailSyncService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    Schema::create('users', function (Blueprint $t) {
        $t->uuid('id')->primary();
        $t->string('name');
        $t->string('email')->unique();
        $t->timestamp('email_verified_at')->nullable();
        $t->string('password');
        $t->rememberToken();
        $t->timestamps();
    });
    Schema::create('google_accounts', function (Blueprint $t) {
        $t->uuid('id')->primary();
        $t->uuid('user_id');
        $t->timestamps();
    });
    Schema::create('job_applications', function (Blueprint $t) {
        $t->uuid('id')->primary();
        $t->uuid('user_id');
        foreach (['title', 'company', 'location', 'type', 'status'] as $column) {
            $t->string($column)->nullable();
        }
        $t->timestamps();
    });
    config(['services.deepseek.api_key' => 'test-key', 'services.openai.api_key' => null]);
});

test('an email only ever moves jobs that belong to the person who received it', function () {
    [$mine, $theirs] = User::factory()->count(2)->create();
    $job = fn (User $user, string $company) => JobApplication::create(['user_id' => $user->id, 'title' => 'Backend Engineer', 'company' => $company, 'status' => 'applied']);
    $otherPersonsJob = $job($theirs, 'Kuda');
    $myJob = $job($mine, 'Paystack');

    Http::fake(['*' => Http::response(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode([
        'is_application_email' => true,
        'details' => ['company' => 'Paystack', 'title' => 'Backend Engineer', 'status' => 'interview'],
    ])]]]])]);

    $detect = new ReflectionMethod(GmailSyncService::class, 'detectJobFromEmail');
    $detect->invoke(app(GmailSyncService::class), $mine, 'Interview', 'We would like to invite you', 'm1');

    expect($myJob->fresh()->status)->toBe('interview')
        ->and($otherPersonsJob->fresh()->status)->toBe('applied');
});
