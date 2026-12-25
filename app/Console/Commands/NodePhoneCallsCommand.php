<?php

namespace App\Console\Commands;

use App\Services\Node\BoxAddress;
use App\Support\EnvFile;
use Illuminate\Console\Command;

/**
 * W-1118 - writes the settings of calls by telephone into .env, before the host step starts the program
 * "Calls by telephone" (scripts/ops/bundle_supervisor.py, step phone_calls). It writes addresses only, no secret:
 * where the telephone provider reaches the sound bridge, and where the call server and its telephone part meet.
 * An address the owner wrote by hand stays.
 */
class NodePhoneCallsCommand extends Command
{
    protected $signature = 'node:phone-calls';

    protected $description = 'Write the settings of calls by telephone (the sound bridge and the telephone part of the call server)';

    public function handle(): int
    {
        if ((string) config('matrix.livekit.api_key') === '' || (string) config('matrix.livekit.api_secret') === '') {
            $this->error('The call server is not set up on this box. Start "Chat and calls" first.');

            return self::FAILURE;
        }
        $new = ['LIVEKIT_REDIS_HOST' => 'redis_queue:6379', 'LIVEKIT_SIP_WS_URL' => preg_replace('#^http#i', 'ws', rtrim((string) config('matrix.livekit.url'), '/'))];
        if (trim((string) EnvFile::read('PHONE_STREAM_URL')) === '') {
            $base = BoxAddress::source() === 'reach' ? BoxAddress::base() : '';
            if (! str_starts_with($base, 'https://')) {
                $this->error('This box has no secure outside address, so the telephone provider cannot reach it. Give the box one on the page Reach this box.');

                return self::FAILURE;
            }
            $new['PHONE_STREAM_URL'] = 'wss://'.substr($base, 8).'/phone-stream';
        }
        EnvFile::write(array_filter($new, fn ($v, $k) => trim((string) EnvFile::read($k)) === '', ARRAY_FILTER_USE_BOTH));
        $this->info('The settings of calls by telephone are written.');

        return self::SUCCESS;
    }
}
