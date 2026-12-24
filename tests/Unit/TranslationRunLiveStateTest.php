<?php

namespace Tests\Unit;

use App\Http\Controllers\System\TranslationCoverageController;
use Tests\TestCase;

/**
 * Wave R, lane run-tooling. A worker of the translation run ends in one of
 * three states: done, failed or halted. None of them is a live lane, so none
 * may count as active or add its rate on /system/translations.
 */
class TranslationRunLiveStateTest extends TestCase
{
    private string $root;

    private string $realBase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->realBase = base_path();
        $this->root = sys_get_temp_dir().'/i18n-live-'.bin2hex(random_bytes(6));
        mkdir($this->root.'/storage/app/i18n-run/workers', 0775, true);
    }

    protected function tearDown(): void
    {
        $this->app->setBasePath($this->realBase);
        (new \Illuminate\Filesystem\Filesystem)->deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_only_a_running_worker_is_active(): void
    {
        foreach (['translating', 'done', 'failed', 'halted'] as $i => $state) {
            file_put_contents(
                $this->root."/storage/app/i18n-run/workers/l{$i}-1.json",
                json_encode(['locale' => "l{$i}", 'state' => $state, 'last_seen' => time(), 'rate' => 2.0, 'done' => 1, 'total' => 10]),
            );
        }
        $controller = $this->app->make(TranslationCoverageController::class);
        $this->app->setBasePath($this->root);

        $live = $controller->progress()->getData(true);

        $this->assertCount(4, $live['workers']);
        $this->assertSame(1, $live['workers_active']);
        $this->assertEquals(2.0, $live['rate']);
    }
}
