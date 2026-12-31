<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Document extends Model
{
    use HasUuids;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'user_id', 'name', 'file_path', 'signed_path', 'status', 'signed_at', 'metadata',
    ];

    protected $casts = [
        'metadata' => 'array',
        'signed_at' => 'datetime',
    ];

    /** @return list<array<string, mixed>> */
    public function fields(): array
    {
        return array_values(array_filter((array) ($this->metadata['fields'] ?? []), 'is_array'));
    }

    /**
     * Swap in one person's fields and leave the other person's alone. The editor sends back everything
     * on the page, so fields that belong to someone else are ignored rather than copied.
     *
     * @param  'owner'|'guest'  $who
     */
    public function replaceFields(string $who, array $incoming): void
    {
        $belongs = fn ($field) => is_array($field) && ($field['owner_type'] ?? 'owner') === $who;
        $others = array_filter($this->fields(), fn ($field) => ! $belongs($field));
        $mine = array_filter($incoming, $belongs);

        $this->metadata = ['fields' => array_values([...$others, ...$mine])] + (array) ($this->metadata ?? []);
    }

    public function hasSignature(): bool
    {
        foreach ($this->fields() as $field) {
            if (in_array($field['type'] ?? null, ['signature', 'initials', 'drawing'], true) && ! empty($field['value'])) {
                return true;
            }
        }

        return false;
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
