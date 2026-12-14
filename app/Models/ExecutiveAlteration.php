<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One proposed alteration of an elected executive office (W-0686).
 *
 * The constituent vote is the multi_jurisdiction_votes row `process_id`
 * (kind exec_office_alter). On a passed vote the change applies through the
 * conversion path: an executive election for the new shape is scheduled, and
 * the office takes the new type and seat count when it is certified.
 */
class ExecutiveAlteration extends Model
{
    use HasUuids;

    public const STATUS_OPEN = 'open';

    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_WAITING = 'waiting';

    public const STATUS_FAILED = 'failed';

    protected $table = 'executive_alterations';

    protected $fillable = [
        'id', 'executive_id', 'legislature_id', 'process_id', 'proposed_by_member_id',
        'target_type', 'member_count', 'prior_type', 'status', 'election_id', 'note', 'decided_at',
    ];

    protected $casts = [
        'member_count' => 'integer',
        'decided_at' => 'datetime',
    ];
}
