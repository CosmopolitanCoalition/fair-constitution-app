<?php

namespace App\Services\FirstStart;

use App\Services\Node\FirstRun;
use App\Services\Node\NodeKits;
use App\Services\Satellite\NodeKind;

/**
 * First start, "What you want": THE ONE MAP from each answer to the parts it switches on and the
 * later first-start steps it adds. No other file holds this map. Pinned by FirstStartUsesTest.
 *
 * The answer ids are the ids of the approved design (public/design/first-start/index.html, USES).
 * The kits are the node kits (NodeProfileService::KITS). The steps are the later screens of the
 * storyboard (docs/design/FIRST_START_FLOW.md): people (13), reach (14), organization (15),
 * community (16).
 *
 * Switching is one way: an answer switches its kits ON. An answer never switches a kit off,
 * because every node starts with every part (ruling 2026-12-13). A satellite box keeps only the
 * kits NodeKind::SATELLITE_KITS gives it; the other kits of an answer come from its main box, and
 * apply() reports them under 'from_main'.
 */
class FirstStartUses
{
    /**
     * @var array<string, array{kits: list<string>, steps: list<string>}>
     */
    public const MAP = [
        'assistant' => ['kits' => ['individual'], 'steps' => []],
        'household' => ['kits' => ['household'], 'steps' => ['people']],
        'org' => ['kits' => ['organization'], 'steps' => ['people', 'organization']],
        'business' => ['kits' => ['organization'], 'steps' => ['organization', 'reach']],
        'trade' => ['kits' => ['community'], 'steps' => ['community']],
        'community' => ['kits' => ['community'], 'steps' => ['community']],
        'host' => ['kits' => ['community'], 'steps' => ['reach']],
    ];

    /** The later steps, in the order the flow shows them. */
    public const STEPS = ['people', 'reach', 'organization', 'community'];

    public function __construct(private readonly NodeKits $kits) {}

    /** @return list<string> the known answer ids, in the order the screen lists them */
    public static function ids(): array
    {
        return array_keys(self::MAP);
    }

    /**
     * The known answers of a list, each once, in the order of MAP. Unknown ids are dropped.
     *
     * @param  array<int, mixed>  $uses
     * @return list<string>
     */
    public static function normalize(array $uses): array
    {
        $given = array_map('strval', array_filter($uses, 'is_scalar'));

        return array_values(array_filter(self::ids(), fn (string $id) => in_array($id, $given, true)));
    }

    /**
     * The kits the answers need, in the order of the node kits. Individual is always in it.
     *
     * @param  array<int, string>  $uses
     * @return list<string>
     */
    public static function kits(array $uses): array
    {
        $need = ['individual'];
        foreach (self::normalize($uses) as $use) {
            $need = array_merge($need, self::MAP[$use]['kits']);
        }

        return array_values(array_intersect(\App\Services\Node\NodeProfileService::KITS, $need));
    }

    /**
     * The later steps the answers add, in flow order.
     *
     * @param  array<int, string>  $uses
     * @return list<string>
     */
    public static function steps(array $uses): array
    {
        $add = [];
        foreach (self::normalize($uses) as $use) {
            $add = array_merge($add, self::MAP[$use]['steps']);
        }

        return array_values(array_intersect(self::STEPS, $add));
    }

    /**
     * Stores the answers on the box record and switches on the kits they need.
     *
     * @param  array<int, mixed>  $uses
     * @return array{uses: list<string>, kits: list<string>, switched_on: list<string>, from_main: list<string>, steps: list<string>}
     */
    public function apply(array $uses, ?string $actorId = null): array
    {
        $uses = self::normalize($uses);
        $kits = self::kits($uses);
        $satellite = NodeKind::isSatellite();

        $switchedOn = [];
        $fromMain = [];
        foreach ($kits as $kit) {
            if (! in_array($kit, NodeKits::SWITCHABLE, true)) {
                continue; // Individual is always on.
            }
            if ($satellite && ! in_array($kit, NodeKind::SATELLITE_KITS, true)) {
                $fromMain[] = $kit;

                continue;
            }
            $this->kits->forget();
            if (! $this->kits->on($kit)) {
                $this->kits->set($kit, true, $actorId);
                $switchedOn[] = $kit;
            }
        }

        if (FirstRun::available()) {
            app(FirstRun::class)->remember(['uses' => $uses, 'uses_at' => now()->toIso8601String()]);
        }

        return ['uses' => $uses, 'kits' => $kits, 'switched_on' => $switchedOn, 'from_main' => $fromMain, 'steps' => self::steps($uses)];
    }

    /** The answers stored on the box record. */
    public static function stored(): array
    {
        $settings = FirstRun::available() ? FirstRun::peek() : null;

        return $settings === null ? [] : self::normalize((array) (FirstRun::record($settings)['uses'] ?? []));
    }
}
