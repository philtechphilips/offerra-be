<?php

use App\Models\JobApplication;
use App\Models\User;
use App\Notifications\GenericNotification;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    Schema::create('users', function (Blueprint $t) {
        $t->uuid('id')->primary();
        $t->string('name');
        $t->string('email')->unique();
        $t->timestamp('email_verified_at')->nullable();
        $t->string('password');
        $t->boolean('notifications_enabled')->default(true);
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
        foreach (['title', 'company', 'location', 'type', 'status', 'follow_up_note'] as $column) {
            $t->string($column)->nullable();
        }
        $t->date('follow_up_date')->nullable();
        $t->timestamps();
    });
});

test('people are reminded on the day, unless they switched reminders off', function () {
    $on = User::factory()->create(['notifications_enabled' => true]);
    $off = User::factory()->create(['notifications_enabled' => false]);
    foreach ([$on, $off] as $user) {
        JobApplication::create([
            'user_id' => $user->id,
            'title' => 'Backend Engineer',
            'company' => 'Paystack',
            'location' => 'Lagos',
            'type' => 'Full-time',
            'status' => 'interview',
            'follow_up_date' => now()->toDateString(),
            'follow_up_note' => 'Technical interview',
        ]);
    }

    Notification::fake();

    $this->artisan('jobs:send-followup-reminders')->assertSuccessful();

    Notification::assertSentTo($on, GenericNotification::class, fn ($notification) => $notification->toArray($on)['title'] === 'Today: Technical interview');
    Notification::assertNotSentTo($off, GenericNotification::class);
});
