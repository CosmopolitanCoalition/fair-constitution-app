<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * What the box's own screen is. Its start program opens /pair with screen=tv (a TV or a monitor on the box) or
 * screen=own (a panel that is built in). /pair often answers with a redirect; the value goes with it, and the
 * browser keeps it (resources/js/lib/boxScreen.js).
 */
class BoxScreen
{
    public const KINDS = ['tv', 'own'];

    public static function with(Request $request, string $to): string
    {
        $screen = $request->query('screen');
        if (! in_array($screen, self::KINDS, true)) {
            return $to;
        }
        [$path, $hash] = array_pad(explode('#', $to, 2), 2, null);

        return $path.(str_contains($path, '?') ? '&' : '?').'screen='.$screen.($hash !== null ? '#'.$hash : '');
    }
}
