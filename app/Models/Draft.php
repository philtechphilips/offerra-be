<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Something the AI wrote for the person to edit and reuse: a letter, a proposal or a practice guide. */
class Draft extends Model
{
    use HasUuids;

    public const COVER_LETTER = 'cover_letter';

    public const PROPOSAL = 'proposal';

    public const INTERVIEW_PREP = 'interview_prep';

    public const KINDS = [self::COVER_LETTER, self::PROPOSAL, self::INTERVIEW_PREP];

    protected $fillable = ['user_id', 'job_application_id', 'kind', 'title', 'job_description', 'content'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function casts(): array
    {
        return ['content' => 'array'];
    }
}
