<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A proposal to add, amend or repeal an additional article of a
 * jurisdiction (W-0714, Art. VII).
 *
 * The article itself is a laws row of kind constitutional_article; its
 * versions are law_versions rows. `path` says which vote decides:
 * `constituents` (a multi_jurisdiction_votes row of kind additional_articles,
 * at the constituent supermajority the vote service computes) or `chamber`
 * (a chamber vote at the legislature's supermajority, used when the
 * jurisdiction has no constituents).
 */
class ArticleProposal extends Model
{
    use HasUuids;

    public const ACTION_ADD = 'add';

    public const ACTION_AMEND = 'amend';

    public const ACTION_REPEAL = 'repeal';

    public const ACTIONS = [self::ACTION_ADD, self::ACTION_AMEND, self::ACTION_REPEAL];

    public const PATH_CONSTITUENTS = 'constituents';

    public const PATH_CHAMBER = 'chamber';

    public const STATUS_OPEN = 'open';

    public const STATUS_ADOPTED = 'adopted';

    public const STATUS_REJECTED = 'rejected';

    /** The subject_type written on the constituent vote row. */
    public const SUBJECT_TYPE = 'article_proposals';

    protected $table = 'article_proposals';

    protected $fillable = [
        'id', 'jurisdiction_id', 'legislature_id', 'proposed_by_member_id', 'action', 'law_id',
        'title', 'body', 'provisions', 'path', 'process_id', 'chamber_proposal_id', 'vote_id',
        'status', 'result_version_no', 'decided_at',
    ];

    protected $casts = [
        'provisions' => 'array',
        'result_version_no' => 'integer',
        'decided_at' => 'datetime',
    ];
}
