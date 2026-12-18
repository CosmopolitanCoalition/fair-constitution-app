<?php

namespace Tests\Unit;

use App\Services\FirstStart\FirstStartUses;
use App\Services\Node\NodeProfileService;
use PHPUnit\Framework\TestCase;

/**
 * First start, "What you want": the one map from each answer to its parts and its later steps
 * (App\Services\FirstStart\FirstStartUses::MAP). DB-free.
 */
class FirstStartUsesTest extends TestCase
{
    public function test_the_map_holds_the_answers_of_the_approved_design(): void
    {
        $this->assertSame(['assistant', 'household', 'org', 'business', 'trade', 'community', 'host'], FirstStartUses::ids());

        // The design file lists the same ids in its USES block.
        $design = (string) file_get_contents(dirname(__DIR__, 2).'/public/design/first-start/index.html');
        $this->assertSame(1, preg_match('/var USES = \[(.*?)\];/s', $design, $block));
        preg_match_all("/id: '([a-z]+)'/", $block[1], $ids);
        $this->assertSame($ids[1], FirstStartUses::ids());
    }

    public function test_every_answer_names_real_kits_and_real_steps(): void
    {
        foreach (FirstStartUses::MAP as $use => $row) {
            $this->assertNotEmpty($row['kits'], $use);
            $this->assertSame([], array_diff($row['kits'], NodeProfileService::KITS), $use);
            $this->assertSame([], array_diff($row['steps'], FirstStartUses::STEPS), $use);
        }
    }

    public function test_each_answer_maps_to_its_parts_and_steps(): void
    {
        $expect = [
            'assistant' => [['individual'], []],
            'household' => [['individual', 'household'], ['people']],
            'org' => [['individual', 'organization'], ['people', 'organization']],
            'business' => [['individual', 'organization'], ['reach', 'organization']],
            'trade' => [['individual', 'community'], ['community']],
            'community' => [['individual', 'community'], ['community']],
            'host' => [['individual', 'community'], ['reach']],
        ];
        foreach ($expect as $use => [$kits, $steps]) {
            $this->assertSame($kits, FirstStartUses::kits([$use]), $use);
            $this->assertSame($steps, FirstStartUses::steps([$use]), $use);
        }
    }

    public function test_answers_combine_once_each_in_flow_order(): void
    {
        $uses = ['host', 'household', 'unknown', 'household', 'trade', 7];

        $this->assertSame(['household', 'trade', 'host'], FirstStartUses::normalize($uses));
        $this->assertSame(['individual', 'household', 'community'], FirstStartUses::kits($uses));
        $this->assertSame(['people', 'reach', 'community'], FirstStartUses::steps($uses));
        $this->assertSame(['individual'], FirstStartUses::kits([]));
        $this->assertSame([], FirstStartUses::steps([]));
    }
}
