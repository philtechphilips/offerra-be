<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserProfile extends Model
{
    use HasUuids;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'user_id',
        'cv_filename',
        'cv_raw_text',
        'parsed_data',
        'parsed_at',
        'is_active',
        'profile_name',
        'file_path',
        'source_profile_id',
        'job_application_id',
    ];

    protected $hidden = ['file_path'];

    protected $casts = [
        'parsed_data' => 'array',
        'parsed_at' => 'datetime',
        'is_active' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** A copy made for one job, rather than a CV the person uploaded or wrote. */
    public function isTailored(): bool
    {
        return $this->source_profile_id !== null || $this->job_application_id !== null || $this->cv_filename === 'optimized_resume.json';
    }
}
