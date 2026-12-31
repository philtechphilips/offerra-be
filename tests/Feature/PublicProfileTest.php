<?php

use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    Schema::create('users', function (Blueprint $t) {
        $t->uuid('id')->primary();
        $t->string('name');
        $t->string('email')->unique();
        $t->timestamp('email_verified_at')->nullable();
        $t->string('password');
        foreach (['username', 'professional_headline', 'location', 'linkedin_url', 'github_url', 'twitter_url', 'portfolio_url', 'profile_theme'] as $column) {
            $t->string($column)->nullable();
        }
        $t->boolean('public_profile_enabled')->default(false);
        $t->rememberToken();
        $t->timestamps();
    });
    Schema::create('google_accounts', function (Blueprint $t) {
        $t->uuid('id')->primary();
        $t->uuid('user_id');
        $t->timestamps();
    });
    Schema::create('user_profiles', function (Blueprint $t) {
        $t->uuid('id')->primary();
        $t->uuid('user_id');
        foreach (['cv_filename', 'cv_path', 'profile_name', 'source_profile_id', 'job_application_id'] as $column) {
            $t->string($column)->nullable();
        }
        $t->longText('cv_raw_text')->nullable();
        $t->json('parsed_data')->nullable();
        $t->boolean('is_active')->default(true);
        $t->timestamp('parsed_at')->nullable();
        $t->timestamps();
    });
});

test('a public page shows the CV without contact details', function () {
    $user = User::factory()->create(['username' => 'tolu', 'public_profile_enabled' => true]);
    UserProfile::forceCreate([
        'user_id' => $user->id,
        'cv_filename' => 'cv.pdf',
        'is_active' => true,
        'parsed_data' => [
            'email' => 'private@example.com',
            'phone' => '+234 801 234 5678',
            'summary' => 'Builds payment systems.',
            'skills' => ['Go', 'PostgreSQL'],
            'work_experience' => [['title' => 'Backend Engineer', 'company' => 'Kora', 'description' => "Built the ledger.\nCut costs."]],
        ],
    ]);

    $response = $this->getJson('/api/u/tolu')->assertOk();

    $response->assertJsonPath('cv.work_experience.0.bullets', ['Built the ledger.', 'Cut costs.']);
    expect($response->content())->not->toContain('private@example.com')->not->toContain('801 234');
});

test('a page that is switched off cannot be opened', function () {
    User::factory()->create(['username' => 'tolu', 'public_profile_enabled' => false]);

    $this->getJson('/api/u/tolu')->assertNotFound();
});
