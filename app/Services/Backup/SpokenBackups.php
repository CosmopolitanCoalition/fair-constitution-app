<?php

namespace App\Services\Backup;

use App\Services\Assistant\Voice\CommandWords;
use App\Services\Flows\Box\BackupGuide;

/**
 * Rows W-0511, W-0513: the acts of the Backups page as one assistant tool. "Back up the whole database
 * every week", "Back up the messages now", "Test the backup", "Get the backup drive ready to unplug".
 *
 * The words become plain values first (prepared), so the approval card names what will happen. Only the
 * owner of the box is heard. The work is done by BackupRequests and BackupDrive, the calls of the page.
 * A backup place, a key or a folder is never set by voice.
 */
class SpokenBackups
{
    public const TOOL = 'bkp_act';

    public const ACTS = ['back_up', 'plan', 'test', 'unplug', 'use_drive'];

    public const PAGE = '/node/backups';

    private const NAMES = ['people' => 'the people backup', 'matrix' => 'the messages backup', 'files' => 'the files backup', 'database' => 'the backup of the whole database'];

    public function __construct(private readonly BackupRequests $requests, private readonly BackupDelivery $delivery, private readonly BackupDrive $drive) {}

    /**
     * The values of the card: act, and where they matter what and how_often. The words are read in the
     * language of the person (c_spoken).
     */
    public static function prepared(array $args): array
    {
        $act = (string) ($args['act'] ?? '');
        $what = (string) ($args['what'] ?? '');
        $often = (string) ($args['how_often'] ?? '');
        if (($text = (string) ($args['text'] ?? '')) !== '') {
            $lex = CommandWords::current();
            $words = CommandWords::norm($text);
            $often = (string) $lex->heldValue('backup_every', $words);
            $what = (string) $lex->heldValue('backup_kinds', $words);
            $act = (string) ($lex->heldValue('backup_acts', $words) ?? ($often !== '' ? 'plan' : 'back_up'));
        }
        $out = ['act' => in_array($act, self::ACTS, true) ? $act : ''];
        if (in_array($act, ['back_up', 'plan', 'test'], true)) {
            $out['what'] = in_array($what, BackupPlans::KINDS, true) ? $what : ($act === 'plan' ? 'database' : ($act === 'test' ? 'all' : 'people'));
        }
        if ($act === 'plan') {
            $out['how_often'] = $often === 'off' || isset(BackupPlans::EVERY[$often]) ? $often : '';
        }

        return $out;
    }

    /** Why the act cannot start, in words, or null. Asked before the approval card. */
    public function missing(string $userId, array $args): ?string
    {
        $a = self::prepared($args);

        return match (true) {
            ! BackupGuide::owns($userId) => __(BackupGuide::NOT_OWNER),
            $a['act'] === '' => __('Say what to do with the backups. For example: back up the whole database every week.'),
            $a['act'] === 'plan' && $a['how_often'] === '' => __('How often should it run? Say every hour, every day, every week or every month.'),
            $a['act'] === 'plan' && $a['how_often'] === 'off' && $a['what'] === 'people' => __('The people backup always runs. You can change how often.'),
            in_array($a['act'], ['unplug', 'use_drive'], true) && $this->delivery->target()?->kind !== 'drive' => __('This box sends its backups to no attached drive.'),
            default => null,
        };
    }

    /** @return array{text: string, data: array<string, mixed>} */
    public function run(string $userId, array $args): array
    {
        if (($no = $this->missing($userId, $args)) !== null) {
            return ['text' => $no, 'data' => []];
        }
        $a = self::prepared($args);
        $what = __(self::NAMES[$a['what'] ?? ''] ?? 'the newest backups');
        if (in_array($a['act'], ['unplug', 'use_drive'], true)) {
            $this->drive->choose((string) $this->delivery->target()->destination, $a['act'] === 'unplug');

            return ['text' => $a['act'] === 'unplug' ? __('The box lets the backup drive go. Unplug it when the Backups page says Safe to unplug.') : __('The box connects the backup drive again.'), 'data' => ['href' => self::PAGE]];
        }
        $why = match ($a['act']) {
            'back_up' => $this->requests->make(true, $a['what']),
            'test' => $this->requests->test(true, $a['what'] === 'all' ? null : $a['what']),
            'plan' => $this->requests->plan(true, $a['what'], $a['how_often'] === 'off' ? ['enabled' => false] : ['enabled' => true, 'every' => $a['how_often']], $userId),
        };
        $text = $why ?? match ($a['act']) {
            'back_up' => __(':what starts in a moment.', ['what' => \Illuminate\Support\Str::ucfirst($what)]),
            'test' => __('The restore test starts within a minute. Your own data is not touched.'),
            'plan' => $a['how_often'] === 'off' ? __(':what does not run by itself any more.', ['what' => \Illuminate\Support\Str::ucfirst($what)]) : __('The plan is saved.'),
        };

        return ['text' => $text, 'data' => ['href' => self::PAGE]];
    }
}
