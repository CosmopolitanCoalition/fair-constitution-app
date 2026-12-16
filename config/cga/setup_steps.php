<?php

/*
|--------------------------------------------------------------------------
| The step list of the setup flow (setup flow wave V1, W-0766)
|--------------------------------------------------------------------------
|
| One source file, read by the server and the page: resources/js/registry/setupSteps.json.
| This loader makes it config('cga.setup_steps'). App\Support\SetupSteps reads it, and
| tests/Feature/SetupStepsParityTest pins that the two are equal.
*/

return (array) json_decode((string) @file_get_contents(resource_path('js/registry/setupSteps.json')), true);
