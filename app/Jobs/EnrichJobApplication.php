<?php

namespace App\Jobs;

use App\Models\JobApplication;
use App\Services\Ai\AiChatService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Adds a short summary and the tech stack to a saved job. Runs after the response is sent, so
 * saving a job never waits for the AI. If it fails the job is still saved, just without them.
 */
class EnrichJobApplication implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public JobApplication $application) {}

    public function handle(AiChatService $ai): void
    {
        $user = $this->application->user;
        if (! $user || ! $ai->isConfigured() || ! $user->hasCredits(1) || mb_strlen(trim((string) $this->application->description)) < 60) {
            return;
        }

        try {
            $data = $ai->json([
                ['role' => 'system', 'content' => 'You summarise job posts. Use only what the post says. Reply with JSON only.'],
                ['role' => 'user', 'content' => "Company: {$this->application->company}\nTitle: {$this->application->title}\n\n".mb_substr((string) $this->application->description, 0, 8000)
                    ."\n\nReply with JSON: {\"summary\": \"two plain sentences on the role\", \"tech_stack\": [\"tools and technologies named in the post\"], \"contact_info\": \"a name or email given in the post, or null\"}"],
            ], 45);

            $user->deductCredits(1, mb_substr("AI Enrichment for job: {$this->application->title} at {$this->application->company}", 0, 250));
            $this->application->update(array_filter([
                'summary' => is_string($data['summary'] ?? null) ? $data['summary'] : null,
                'tech_stack' => is_array($data['tech_stack'] ?? null) ? array_values(array_filter($data['tech_stack'], 'is_string')) : null,
                'contact_info' => is_string($data['contact_info'] ?? null) ? $data['contact_info'] : null,
            ]));
        } catch (\Throwable $e) {
            Log::warning('Job enrichment failed', ['job' => $this->application->id, 'error' => $e->getMessage()]);
        }
    }
}
