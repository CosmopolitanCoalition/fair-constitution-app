<?php

namespace App\Services\Flows\Box;

/**
 * W-0527: the help documents of the outside services people connect most. One file names them:
 * resources/js/lib/setupHelp.json. The words are in the catalogue c_setuphelp; the page /help/setup/<service>
 * shows them, and scripts/learn/write_setup_help.mjs writes the same text to docs/guides/setup/<service>.md.
 *
 * A picture of step n is the file public/setup-help/<service>/<n>.png. The page shows it when the file is there.
 * A video shows only when the file names its address (`video`).
 */
final class SetupHelp
{
    private static ?array $data = null;

    /** @return array<string, array{steps: int, console: string, setup: string, video: string}> */
    public static function all(): array
    {
        return self::$data ??= (array) (json_decode((string) @file_get_contents(resource_path('js/lib/setupHelp.json')), true)['services'] ?? []);
    }

    public static function find(string $service): ?array
    {
        return self::all()[$service] ?? null;
    }

    /** The help page of a service, or null when it has no document. */
    public static function href(string $service): ?string
    {
        return self::find($service) === null ? null : '/help/setup/'.$service;
    }

    /** The address of the video of a service. Null when none is set or when it is not an https address. */
    public static function video(string $service): ?string
    {
        $v = (string) (self::find($service)['video'] ?? '');

        return str_starts_with($v, 'https://') ? $v : null;
    }

    /** @return array<int, string> step number => address, for the pictures that are on this box */
    public static function pictures(string $service): array
    {
        $out = [];
        for ($n = 1; $n <= (int) (self::find($service)['steps'] ?? 0); $n++) {
            if (is_file(public_path("setup-help/$service/$n.png"))) {
                $out[$n] = "/setup-help/$service/$n.png";
            }
        }

        return $out;
    }
}
