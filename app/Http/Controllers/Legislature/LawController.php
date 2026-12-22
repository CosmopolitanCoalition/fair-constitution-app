<?php

namespace App\Http\Controllers\Legislature;

use App\Http\Controllers\Controller;
use App\Models\Law;
use App\Models\PublicRecord;
use App\Support\JurisdictionContext;
use App\Support\SurfaceMeta;
use Inertia\Inertia;
use Inertia\Response;

/**
 * GET /laws/{law}: the page of one law (work row W-0700). Anyone may read it.
 *
 * It shows the text in force, the versions, where the law came from and the public endorsements
 * of the law (CivicEndorsements.vue, kind "law"). A law of a bill, of a referendum or of a petition
 * has the same page. The page files nothing by itself.
 */
class LawController extends Controller
{
    /** The versions listed on the page, newest first. */
    private const MAX_VERSIONS = 50;

    public function show(Law $law): Response
    {
        $current = $law->currentVersion();
        $place = $law->jurisdiction;
        $seq = PublicRecord::query()->where('subject_type', 'law')->where('subject_id', (string) $law->id)->value('audit_seq');

        return Inertia::render('Legislature/LawDetail', [
            'surface' => SurfaceMeta::for('legislature/bill-detail'),
            'jurisdictionContext' => $place !== null ? JurisdictionContext::for($place) : null,
            'law' => [
                'id' => (string) $law->id,
                'title' => (string) $law->title,
                'act_number' => (string) $law->act_number,
                'kind' => (string) $law->kind,
                'origin' => (string) $law->origin,
                'status' => (string) $law->status,
                'version' => (int) $law->current_version_no,
                'enacted_at' => $law->enacted_at?->toIso8601String(),
                'effective_at' => $law->effective_at?->toIso8601String(),
                'text' => (string) ($current?->text ?? ''),
                'place' => $place !== null ? ['name' => (string) $place->name, 'href' => '/jurisdictions/'.$place->slug] : null,
                'bill_href' => $law->enacting_bill_id !== null ? '/bills/'.$law->enacting_bill_id : null,
                'record_href' => $seq !== null ? '/system/audit-chain?seq='.$seq : '/system/public-records',
            ],
            'versions' => $law->versions()->orderByDesc('version_no')->limit(self::MAX_VERSIONS)->get(['id', 'version_no', 'source', 'created_at'])
                ->map(fn ($v) => ['no' => (int) $v->version_no, 'source' => (string) $v->source, 'created_at' => $v->created_at?->toIso8601String()])
                ->values()->all(),
        ]);
    }
}
