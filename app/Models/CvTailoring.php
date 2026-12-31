<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CvTailoring extends Model
{
    use HasUuids;

    protected $fillable = [
        'user_id', 'job_application_id', 'user_profile_id', 'saved_profile_id',
        'job_title', 'company', 'job_description', 'result', 'decisions',
        'score_before', 'score_after',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function jobApplication(): BelongsTo
    {
        return $this->belongsTo(JobApplication::class);
    }

    /** What a list needs, without the full edits. */
    public function summary(): array
    {
        return $this->only(['id', 'job_application_id', 'saved_profile_id', 'job_title', 'company', 'score_before', 'score_after', 'created_at', 'updated_at']);
    }

    protected function casts(): array
    {
        return [
            'result' => 'array',
            'decisions' => 'array',
            'score_before' => 'integer',
            'score_after' => 'integer',
        ];
    }
}
