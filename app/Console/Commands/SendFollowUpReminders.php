<?php

namespace App\Console\Commands;

use App\Models\JobApplication;
use App\Notifications\GenericNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class SendFollowUpReminders extends Command
{
    protected $signature = 'jobs:send-followup-reminders';

    protected $description = 'Send follow-up reminder notifications for job applications due today';

    public function handle(): void
    {
        $today = now()->toDateString();

        $jobs = JobApplication::with('user')
            ->whereDate('follow_up_date', $today)
            ->where('status', '!=', 'rejected')
            ->whereHas('user', fn ($query) => $query->where('notifications_enabled', true))
            ->get();

        $this->info("Found {$jobs->count()} follow-up reminder(s) for {$today}.");

        foreach ($jobs as $job) {
            try {
                $job->user->notify(new GenericNotification(
                    title: $job->follow_up_note ? "Today: {$job->follow_up_note}" : "Follow up with {$job->company} today",
                    message: "{$job->title} at {$job->company}.",
                    type: 'follow_up',
                    action_url: '/dashboard/applications/'.$job->id,
                ));

                Log::info("Follow-up reminder sent for job #{$job->id} to user #{$job->user_id}");
            } catch (\Exception $e) {
                Log::error("Failed to send follow-up reminder for job #{$job->id}: ".$e->getMessage());
            }
        }

        $this->info('Follow-up reminders dispatched.');
    }
}
