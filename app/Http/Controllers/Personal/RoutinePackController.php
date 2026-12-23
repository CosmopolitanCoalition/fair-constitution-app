<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Routines\Pack\PackImporter;
use App\Services\Routines\Pack\Placeholders;
use App\Services\Routines\Pack\RoutinePack;
use App\Services\Routines\Routines;
use Illuminate\Http\Request;

/**
 * Lane routine-pack (W-0677). The templates section of the routines page, the fill of open
 * placeholders, and the import of the flows of a feature package. Each request reads and changes
 * only the signed-in person's own routines.
 */
class RoutinePackController extends Controller
{
    public function __construct(private readonly RoutinePack $pack, private readonly Routines $routines) {}

    /** The built-in templates, with their steps and their placeholders. */
    public function templates(Request $r)
    {
        return ['templates' => $this->pack->list((string) $r->user()->id)];
    }

    /** The second step of adding a template: the filled placeholders and the name. */
    public function add(Request $r, string $id)
    {
        $d = $r->validate(['name' => 'nullable|string|max:80', 'values' => 'nullable|array|max:20', 'values.*' => 'nullable|max:'.Placeholders::MAX_FILL]);
        $uid = (string) $r->user()->id;
        $saved = $this->pack->add($uid, $id, $d['values'] ?? [], $d['name'] ?? null);
        abort_if(is_string($saved), 422, is_string($saved) ? $saved : '');

        return ['id' => $saved['id'], 'needs' => $saved['needs'], 'routines' => $this->routines->list($uid)];
    }

    /** The placeholders still open in one of the person's routines. */
    public function open(Request $r, string $id)
    {
        $open = $this->pack->open((string) $r->user()->id, $id);
        abort_if($open === null, 404);

        return ['open' => $open];
    }

    /** The person fills open placeholders of one of their routines. */
    public function fill(Request $r, string $id)
    {
        $d = $r->validate(['values' => 'required|array|max:40', 'values.*' => 'nullable|max:'.Placeholders::MAX_FILL]);
        $uid = (string) $r->user()->id;
        $problem = $this->pack->fillRoutine($uid, $id, $d['values']);
        abort_if($problem !== null, 422, (string) $problem);

        return ['open' => $this->pack->open($uid, $id) ?? [], 'routines' => $this->routines->list($uid)];
    }

    /** Reads a feature package and brings its flows in as routines of the person, switched off. */
    public function import(Request $r)
    {
        $d = $r->validate(['file' => 'nullable|file|max:256', 'text' => 'nullable|string|max:'.PackImporter::MAX_FILE_BYTES]);
        $text = isset($d['file']) ? (string) file_get_contents($d['file']->getRealPath()) : (string) ($d['text'] ?? '');
        $uid = (string) $r->user()->id;
        $report = app(PackImporter::class)->import($uid, $text);
        abort_if(is_string($report), 422, is_string($report) ? $report : '');

        return ['report' => $report, 'routines' => $this->routines->list($uid)];
    }
}
