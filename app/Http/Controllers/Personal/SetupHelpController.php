<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Flows\Box\SetupHelp;
use Inertia\Inertia;
use Inertia\Response;

/** W-0527: the help document of one outside service, for everyone signed in. Its words are in the catalogue. */
class SetupHelpController extends Controller
{
    public function show(string $service): Response
    {
        $help = SetupHelp::find($service);
        abort_if($help === null, 404);

        return Inertia::render('Help/Setup', ['service' => $service, 'help' => ['video' => SetupHelp::video($service)] + $help, 'pictures' => (object) SetupHelp::pictures($service)]);
    }
}
