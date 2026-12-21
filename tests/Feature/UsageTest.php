<?php

use App\Models\Document;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

// The app's migrations are written for MySQL, so this test builds just the tables it needs.
beforeEach(function () {
    Schema::create('users', function (Blueprint $t) {
        $t->uuid('id')->primary();
        $t->string('name');
        $t->string('email')->unique();
        $t->timestamp('email_verified_at')->nullable();
        $t->string('password');
        $t->rememberToken();
        $t->integer('credits')->default(0);
        $t->timestamps();
    });
    Schema::create('google_accounts', function (Blueprint $t) {
        $t->uuid('id')->primary();
        $t->uuid('user_id');
        $t->timestamps();
    });
    Schema::create('settings', function (Blueprint $t) {
        $t->uuid('id')->primary();
        $t->string('key');
        $t->text('value')->nullable();
        $t->string('type')->nullable();
        $t->timestamps();
    });
    Schema::create('credit_logs', function (Blueprint $t) {
        $t->uuid('id')->primary();
        $t->uuid('user_id');
        $t->integer('amount');
        $t->string('type');
        $t->string('description')->nullable();
        $t->timestamps();
    });
    Schema::create('documents', function (Blueprint $t) {
        $t->uuid('id')->primary();
        $t->uuid('user_id');
        $t->string('name');
        $t->string('file_path');
        $t->string('signed_path')->nullable();
        $t->string('status');
        $t->timestamp('signed_at')->nullable();
        $t->json('metadata')->nullable();
        $t->timestamps();
    });
});

test('free mode records each AI use at zero cost without charging', function () {
    $user = User::factory()->create(['credits' => 5]);

    expect($user->deductCredits(2, 'Resume Architect: Optimized for Job Description'))->toBeTrue();

    $user->refresh();
    expect($user->credits)->toBe(5);
    expect($user->creditLogs()->first())
        ->amount->toEqual(0)
        ->type->toBe('usage');
});

test('usage counts each tool and signed documents', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $user->deductCredits(1, 'Resume Architect: Optimized for Job Description');
    $user->deductCredits(1, 'Resume Architect: Optimized for Job Description');
    $user->deductCredits(1, 'Professional Cover Letter Generation');
    $user->deductCredits(1, 'High-Impact Proposal Generation');
    $user->deductCredits(1, 'Interview Prep Guide: Analysis & STAR Method Answers');
    $user->deductCredits(1, 'Social Bio Generation for Profile');

    Document::create(['user_id' => $user->id, 'name' => 'a.pdf', 'file_path' => 'a.pdf', 'status' => 'signed']);
    Document::create(['user_id' => $user->id, 'name' => 'b.pdf', 'file_path' => 'b.pdf', 'status' => 'pending']);

    $this->getJson('/api/user/usage')
        ->assertOk()
        ->assertJson([
            'cv_optimisations' => 2,
            'letters_and_proposals' => 2,
            'practice_sessions' => 1,
            'documents_signed' => 1,
        ])
        ->assertJsonPath('since', fn ($since) => $since !== null);
});
