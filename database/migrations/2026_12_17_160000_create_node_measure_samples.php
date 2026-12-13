<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * node_measure_samples: one row each time a service of this node is measured (W-0514).
 * A row holds the memory in use, the number of processes and the disk in use, as far as each could be read.
 * memory_kind says where the memory number comes from: measured (read from the running service)
 * or configured (the share set in the service's own settings, when the real use cannot be read).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('node_measure_samples')) {
            return;
        }
        Schema::create('node_measure_samples', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('service', 40);
            $t->string('source', 12); // cgroup|database|redis|host
            $t->unsignedBigInteger('memory_bytes')->nullable();
            $t->string('memory_kind', 12)->nullable(); // measured|configured
            $t->unsignedBigInteger('memory_limit_bytes')->nullable();
            $t->unsignedInteger('processes')->nullable();
            $t->unsignedBigInteger('disk_bytes')->nullable();
            $t->text('detail')->nullable();
            $t->timestampTz('sampled_at');
            $t->index(['service', 'sampled_at']);
            $t->index('sampled_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('node_measure_samples');
    }
};
