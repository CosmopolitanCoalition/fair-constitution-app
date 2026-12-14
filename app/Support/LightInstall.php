<?php

namespace App\Support;

/**
 * Light install (light-install lane, W-0722): is this box a light install, and what the
 * dormant community part says.
 *
 * scripts/install/light-install.sh installs a small board with only the parts a person and a
 * household need. The community part is in the code but dormant: the map-data pipeline, the
 * large queue and the chat server are not running, and the engine pumps and the world's clocks
 * are off. Reading communities that other nodes host still works on every box; only hosting
 * one here is dormant.
 */
final class LightInstall
{
    /** The sentence every dormant community page shows. */
    public const SENTENCE = 'Hosting a community is dormant on this box. This box has little memory, so only your own tools and your household run here.';

    /** True on a box the light installer set up. */
    public static function active(): bool
    {
        return strtolower(trim((string) config('light_install.profile', 'full'))) === 'light';
    }

    /** The memory in whole GB the full install needs, rounded up, or null when the installer did not say. */
    public static function wakeGb(): ?int
    {
        $mb = (int) config('light_install.bound_mb', 0);

        return $mb > 0 ? (int) ceil($mb / 1024) : null;
    }

    /**
     * What the dormant page shows: whether the community part is dormant here, the sentence,
     * and the steps that wake it on a bigger computer. The commands are shown, never run.
     *
     * @return array{dormant: bool, sentence: string, wake_gb: int|null, version: string|null, steps: list<array{id: string, command: string|null, href: string|null}>}
     */
    public static function state(): array
    {
        $dormant = self::active();
        $version = trim((string) config('light_install.version', ''));

        return [
            'dormant' => $dormant,
            'sentence' => $dormant ? self::SENTENCE : '',
            'wake_gb' => self::wakeGb(),
            'version' => $version === '' ? null : $version,
            'steps' => $dormant ? [
                ['id' => 'backup', 'command' => null, 'href' => '/node/backups'],
                ['id' => 'install', 'command' => './get-started.sh', 'href' => null],
                ['id' => 'restore', 'command' => null, 'href' => '/node/backups'],
                ['id' => 'same_box', 'command' => './get-started.sh --full', 'href' => null],
            ] : [],
        ];
    }
}
