<?php

use App\Models\JobApplication;
use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

// The older migrations are written for MySQL, so build the tables they made, then run this feature's own migrations.
beforeEach(function () {
    Schema::create('users', function (Blueprint $t) {
        $t->uuid('id')->primary();
        $t->string('name');
        $t->string('email')->unique();
        $t->timestamp('email_verified_at')->nullable();
        $t->string('password');
        $t->string('ai_tone')->nullable();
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
    Schema::create('user_profiles', function (Blueprint $t) {
        $t->uuid('id')->primary();
        $t->uuid('user_id');
        $t->string('cv_filename')->nullable();
        $t->string('profile_name')->nullable();
        $t->longText('cv_raw_text')->nullable();
        $t->json('parsed_data')->nullable();
        $t->timestamp('parsed_at')->nullable();
        $t->boolean('is_active')->default(true);
        $t->timestamps();
    });
    Schema::create('job_applications', function (Blueprint $t) {
        $t->uuid('id')->primary();
        $t->uuid('user_id');
        foreach (['title', 'company', 'location', 'type', 'salary', 'job_url', 'company_url', 'status', 'follow_up_note'] as $column) {
            $t->string($column)->nullable();
        }
        $t->boolean('is_remote')->default(false);
        $t->longText('description')->nullable();
        $t->text('contact_info')->nullable();
        $t->text('summary')->nullable();
        $t->json('tech_stack')->nullable();
        $t->integer('cv_match_score')->nullable();
        $t->json('cv_match_details')->nullable();
        $t->date('follow_up_date')->nullable();
        $t->timestamps();
    });
    Schema::create('user_signatures', function (Blueprint $t) {
        $t->uuid('id')->primary();
        $t->uuid('user_id');
        $t->text('signature_data');
        $t->timestamps();
    });
    foreach (glob(database_path('migrations/2026_12_31_*.php')) as $migration) {
        (require $migration)->up();
    }

    config(['services.deepseek.api_key' => 'test-key', 'services.openai.api_key' => null]);
    $this->user = User::factory()->create();
    Sanctum::actingAs($this->user);
    $this->cv = UserProfile::create([
        'user_id' => $this->user->id,
        'cv_filename' => 'ada.pdf',
        'profile_name' => 'ada',
        'is_active' => true,
        'parsed_data' => [
            'full_name' => 'Ada Obi',
            'summary' => 'Backend engineer.',
            'skills' => ['PHP', 'PostgreSQL'],
            'work_experience' => [[
                'title' => 'Backend Engineer', 'company' => 'Acme', 'duration' => '2020 to now',
                'bullets' => ['Worked on moving our services to AWS.', 'Ran EKS clusters for 12 services.'],
            ]],
            'education' => [['degree' => 'BEng', 'institution' => 'UNILAG', 'year' => '2019']],
        ],
    ]);
    $this->job = JobApplication::create([
        'user_id' => $this->user->id, 'title' => 'Senior Backend Engineer', 'company' => 'Paystack', 'status' => 'tracking',
        'description' => str_repeat('We need Kubernetes, AWS and Kafka experience for our payments platform. ', 3),
    ]);
});

function fakeAi(array $data, string $finish = 'stop', int $status = 200): void
{
    Http::fake(['api.deepseek.com/*' => Http::response(['choices' => [['finish_reason' => $finish, 'message' => ['content' => json_encode($data)]]]], $status)]);
}

function tailoringAnswer(): array
{
    return [
        'job' => ['title' => 'Senior Backend Engineer', 'company' => 'Paystack'],
        'requirements' => [
            ['label' => 'Kubernetes', 'type' => 'skill', 'importance' => 'must', 'terms' => ['Kubernetes'], 'evidence' => 'Ran EKS clusters'],
            ['label' => 'AWS', 'type' => 'skill', 'importance' => 'must', 'terms' => ['AWS'], 'evidence' => 'moving our services to AWS'],
            ['label' => 'Kafka', 'type' => 'skill', 'importance' => 'nice', 'terms' => ['Kafka'], 'evidence' => 'Built Kafka pipelines'],
        ],
        'edits' => [
            ['target' => 'e0b0', 'after' => 'Led the move of our services to AWS.', 'reason' => 'Says what you did', 'requirements' => ['AWS'], 'question' => 'How many services did you move?'],
            ['target' => 'e0b1', 'after' => 'Ran Kubernetes (EKS) clusters for 12 services.', 'reason' => 'Uses the post’s word', 'requirements' => ['Kubernetes']],
            ['target' => 'summary', 'after' => 'Backend engineer who cut costs by 38% with Kafka.', 'reason' => 'Stronger', 'requirements' => ['Kafka']],
            ['target' => 'e9b9', 'after' => 'A line that does not exist.', 'reason' => '', 'requirements' => []],
        ],
        'skills_to_add' => ['AWS', 'Terraform'],
        'gaps' => [['requirement' => 'Kafka', 'advice' => 'Mention any queue you have used.']],
    ];
}

test('tailoring keeps to what the CV can back up', function () {
    fakeAi(tailoringAnswer());

    $response = $this->postJson('/api/cv/tailor', ['job_id' => $this->job->id])->assertCreated();
    $result = $response->json('result');
    $edits = collect($result['edits'])->keyBy('id');

    expect($edits->keys()->all())->toBe(['e0b0', 'e0b1', 'summary'])
        ->and($edits['e0b0']['check'])->toBeNull()
        ->and($edits['e0b1']['check'])->toBeNull()
        ->and($edits['summary']['check'])->toContain('Kafka')
        ->and($result['skills_to_add'])->toBe(['AWS', 'Kubernetes'])
        ->and(collect($result['gaps'])->pluck('requirement')->all())->toBe(['Kafka'])
        ->and($response->json('decisions.edits.summary.on'))->toBeFalse()
        ->and($response->json('decisions.edits.e0b1.on'))->toBeTrue();

    // Kubernetes 0.4 → 1, AWS 1 → 1, Kafka 0 → 0, weighted 3:3:1.
    expect($response->json('score_before'))->toBe(60)->and($response->json('score_after'))->toBe(86);
    expect($this->job->fresh())->cv_match_score->toEqual(60)->cv_match_details->gaps->toBe(['Kafka']);
});

test('a made-up number is held back for the person to check', function () {
    $answer = tailoringAnswer();
    $answer['edits'] = [['target' => 'e0b0', 'after' => 'Moved 40 services to AWS.', 'reason' => '', 'requirements' => []]];
    fakeAi($answer);

    $edit = $this->postJson('/api/cv/tailor', ['job_id' => $this->job->id])->assertCreated()->json('result.edits.0');

    expect($edit['check'])->toContain('40');
});

test('saving makes a copy and leaves the original CV and default alone', function () {
    fakeAi(tailoringAnswer());
    $id = $this->postJson('/api/cv/tailor', ['job_id' => $this->job->id])->json('id');
    $original = $this->cv->fresh()->parsed_data;

    $this->putJson("/api/cv/tailorings/{$id}", ['decisions' => [
        'edits' => ['e0b0' => ['on' => true, 'text' => 'Led our move to AWS.'], 'e0b1' => ['on' => false, 'text' => 'x']],
        'skills' => ['AWS'],
    ]])->assertOk();
    $saved = $this->postJson("/api/cv/tailorings/{$id}/save")->assertOk()->json('profile');

    expect($saved['id'])->not->toBe($this->cv->id)
        ->and($saved['profile_name'])->toBe('CV for Senior Backend Engineer at Paystack')
        ->and($saved['is_active'])->toBeFalse()
        ->and($saved['parsed_data']['work_experience'][0]['bullets'])->toBe(['Led our move to AWS.', 'Ran EKS clusters for 12 services.'])
        ->and($saved['parsed_data']['education'][0]['degree'])->toBe('BEng')
        ->and($saved['parsed_data']['skills'])->toBe(['PHP', 'PostgreSQL', 'AWS'])
        ->and($this->cv->fresh())->parsed_data->toBe($original)->is_active->toBeTrue();

    // Saving again updates the same copy.
    $again = $this->postJson("/api/cv/tailorings/{$id}/save")->json('profile.id');
    expect($again)->toBe($saved['id'])->and(UserProfile::count())->toBe(2);
});

test('a cut-off or empty AI answer is reported and never charged', function (array $data, string $finish) {
    fakeAi($data, $finish);

    $this->postJson('/api/cv/tailor', ['job_id' => $this->job->id])
        ->assertStatus(502)->assertJsonPath('error_code', 'AI_UNAVAILABLE');

    expect($this->user->creditLogs()->count())->toBe(0);
})->with([
    'cut off' => [['requirements' => []], 'length'],
    'no requirements' => [['requirements' => [], 'edits' => []], 'stop'],
]);

test('a retired model name falls back to the current one', function () {
    config(['services.deepseek.model' => 'old-model']);
    Http::fakeSequence('api.deepseek.com/*')
        ->push(['error' => ['message' => 'Model Not Exist']], 400)
        ->push(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode(tailoringAnswer())]]]]);

    $this->postJson('/api/cv/tailor', ['job_id' => $this->job->id])->assertCreated();
    Http::assertSent(fn ($request) => $request['model'] === 'deepseek-flash');
});

test('people cannot reach each other’s tailorings, jobs or drafts', function () {
    fakeAi(tailoringAnswer());
    $id = $this->postJson('/api/cv/tailor', ['job_id' => $this->job->id])->json('id');
    Sanctum::actingAs(User::factory()->create());

    $this->getJson("/api/cv/tailorings/{$id}")->assertNotFound();
    $this->postJson("/api/cv/tailorings/{$id}/save")->assertNotFound();
    $this->postJson('/api/cv/tailor', ['job_id' => $this->job->id])->assertNotFound();
    $this->getJson('/api/drafts')->assertOk()->assertJsonCount(0, 'data');
});

test('tailoring asks for a description when the job has none', function () {
    $this->job->update(['description' => null]);

    $this->postJson('/api/cv/tailor', ['job_id' => $this->job->id])
        ->assertStatus(422)->assertJsonPath('error_code', 'NEEDS_DESCRIPTION');
});

test('a cover letter is kept as a draft on its job', function () {
    fakeAi(['cover_letter' => "Dear Paystack team,\n\nHello.", 'strategic_approach' => 'AWS']);

    $draft = $this->postJson('/api/cv/cover-letter', ['job_id' => $this->job->id, 'tone' => 'conversational'])->assertOk()->json('draft_id');
    $this->putJson("/api/drafts/{$draft}", ['content' => ['cover_letter' => 'Edited']])->assertOk();
    $this->getJson("/api/drafts/{$draft}")->assertOk()->assertJsonPath('content.cover_letter', 'Edited');

    $this->getJson("/api/drafts?kind=cover_letter&job_id={$this->job->id}")
        ->assertJsonPath('data.0.content.cover_letter', 'Edited')
        ->assertJsonPath('data.0.content.tone', 'conversational')
        ->assertJsonPath('data.0.title', 'Senior Backend Engineer at Paystack');
});

test('auto-fill leaves out anything it was not sure of', function () {
    fakeAi(['answers' => ['name' => 'Ada Obi', 'visa' => null, 'invented' => 'x']]);

    $this->postJson('/api/cv/autofill', ['fields' => [['id' => 'name', 'label' => 'Name'], ['id' => 'visa', 'label' => 'Do you need sponsorship?']]])
        ->assertOk()
        ->assertExactJson(['success' => true, 'filled_fields' => ['name' => 'Ada Obi'], 'left_blank' => ['visa']]);
});

test('a job can be saved without a link, and the same link is saved once', function () {
    Http::fake();
    $this->postJson('/api/jobs', ['title' => 'Designer', 'company' => 'Kuda'])->assertCreated();

    $url = 'https://www.linkedin.com/jobs/view/1?'.str_repeat('trk=abc&', 60);
    $this->postJson('/api/jobs', ['title' => 'A', 'company' => 'B', 'url' => $url])->assertCreated();
    $this->postJson('/api/jobs', ['title' => 'A', 'company' => 'B', 'url' => $url, 'description' => 'Now with details'])
        ->assertOk()->assertJsonPath('already_saved', true)->assertJsonPath('job.description', 'Now with details');
});

test('the scheduler link stays shut when no secret is set', function () {
    config(['app.cron_secret' => null]);
    $this->getJson('/api/cron/run')->assertUnauthorized();
    $this->getJson('/api/cron/run?secret=')->assertUnauthorized();
});
