<?php

use App\Models\Document;
use App\Models\SignRequest;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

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
    Schema::create('documents', function (Blueprint $t) {
        $t->uuid('id')->primary();
        $t->uuid('user_id');
        $t->string('name');
        $t->string('file_path');
        $t->string('signed_path')->nullable();
        $t->string('status')->default('pending');
        $t->timestamp('signed_at')->nullable();
        $t->json('metadata')->nullable();
        $t->timestamps();
    });
    Schema::create('sign_requests', function (Blueprint $t) {
        $t->uuid('id')->primary();
        $t->uuid('user_id');
        $t->uuid('document_id');
        $t->string('receiver_email');
        $t->string('receiver_name')->nullable();
        $t->string('status')->default('pending');
        $t->string('access_token')->unique();
        $t->timestamp('signed_at')->nullable();
        $t->json('metadata')->nullable();
        $t->timestamps();
    });

    Storage::fake('local');
    $this->user = User::factory()->create();
    Storage::disk('local')->put('documents/offer.pdf', 'original');
    $this->doc = Document::create(['user_id' => $this->user->id, 'name' => 'offer.pdf', 'file_path' => 'documents/offer.pdf', 'status' => 'pending']);
});

$field = fn (string $id, string $type, string $value, string $owner) => ['id' => $id, 'type' => $type, 'value' => $value, 'owner_type' => $owner];

test('typing on a document does not mark it signed, a signature does', function () use ($field) {
    Sanctum::actingAs($this->user);
    $url = "/api/documents/{$this->doc->id}/save-signed";

    $this->postJson($url, ['pdf_base64' => base64_encode('one'), 'fields' => [$field('a', 'text', 'Tolu', 'owner')]])->assertOk();
    expect($this->doc->fresh()->status)->toBe('pending');
    $first = $this->doc->fresh()->signed_path;

    $this->postJson($url, ['pdf_base64' => base64_encode('two'), 'fields' => [$field('a', 'text', 'Tolu', 'owner'), $field('b', 'signature', 'data:image/png;base64,x', 'owner')]])->assertOk();
    $doc = $this->doc->fresh();
    expect($doc->status)->toBe('signed')->and($doc->fields())->toHaveCount(2);
    Storage::disk('local')->assertMissing($first);
    Storage::disk('local')->assertExists($doc->signed_path);
    Storage::disk('local')->assertExists('documents/offer.pdf');
});

test('removing every field really removes them', function () use ($field) {
    Sanctum::actingAs($this->user);
    $this->doc->replaceFields('owner', [$field('a', 'text', 'Tolu', 'owner')]);
    $this->doc->save();

    $this->postJson("/api/documents/{$this->doc->id}/save-signed", ['pdf_base64' => base64_encode('x'), 'fields' => []])->assertOk();

    expect($this->doc->fresh()->fields())->toBe([]);
});

test('a guest adds their own fields without copying or changing the owner’s', function () use ($field) {
    $this->doc->replaceFields('owner', [$field('a', 'signature', 'owner-ink', 'owner')]);
    $this->doc->signed_path = 'documents/stamped.pdf';
    $this->doc->save();
    Storage::disk('local')->put('documents/stamped.pdf', 'stamped');
    SignRequest::create(['user_id' => $this->user->id, 'document_id' => $this->doc->id, 'receiver_email' => 'a@example.com', 'access_token' => 'tok', 'status' => 'pending']);

    $file = $this->get('/api/sign/tok/file')->assertOk()->baseResponse->getFile();
    expect(file_get_contents($file->getPathname()))->toBe('original');

    $this->postJson('/api/sign/tok', [
        'pdf_base64' => base64_encode('both'),
        'finalize' => true,
        'fields' => [$field('a', 'signature', 'changed', 'owner'), $field('g', 'signature', 'guest-ink', 'guest')],
    ])->assertOk();

    $fields = collect($this->doc->fresh()->fields());
    expect($fields)->toHaveCount(2)
        ->and($fields->firstWhere('id', 'a')['value'])->toBe('owner-ink')
        ->and($fields->firstWhere('id', 'g')['value'])->toBe('guest-ink');
});
