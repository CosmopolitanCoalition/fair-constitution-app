<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Lane civic-endorse (W-0700): one public endorsement of a bill, a law, a referendum question, a
 * petition or a chamber vote, by a person or an organization.
 *
 * Candidate endorsements stay in the endorsements table (App\Models\Endorsement). Both are written
 * by the same forms, F-IND-025 (endorse) and F-IND-026 (withdraw). A row is never deleted: a
 * withdrawal sets withdrawn_at and is_active false, and endorsing again reuses the row.
 */
class CivicEndorsement extends Model
{
    use HasUuids;

    protected $table = 'civic_endorsements';

    public const SUBJECT_BILL = 'bill';
    public const SUBJECT_LAW = 'law';
    public const SUBJECT_REFERENDUM = 'referendum';
    public const SUBJECT_PETITION = 'petition';
    public const SUBJECT_CHAMBER_VOTE = 'chamber_vote';

    /** @var list<string> the subjects a civic endorsement may name. */
    public const SUBJECTS = [
        self::SUBJECT_BILL,
        self::SUBJECT_LAW,
        self::SUBJECT_REFERENDUM,
        self::SUBJECT_PETITION,
        self::SUBJECT_CHAMBER_VOTE,
    ];

    protected $fillable = [
        'id',
        'subject_type',
        'subject_id',
        'jurisdiction_id',
        'endorser_type',
        'endorser_id',
        'acted_by_user_id',
        'statement',
        'endorsed_at',
        'withdrawn_at',
        'is_active',
    ];

    protected $casts = [
        'endorsed_at' => 'datetime',
        'withdrawn_at' => 'datetime',
        'is_active' => 'boolean',
    ];

    public function scopeActive($query)
    {
        return $query->where('is_active', true)->whereNull('withdrawn_at');
    }
}
