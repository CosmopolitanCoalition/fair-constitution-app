<?php

namespace App\Services\Backup;

use App\Services\Credentials\PersonalSecrets;
use App\Support\CredentialVault;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Sends the newest backup of a kind to the backup target, a second place the operator chose.
 *
 * A target is one of: a folder (a mounted disk or share), an rsync-over-ssh destination, or an
 * S3-compatible bucket. A key for the target is kept in the credential vault, never in a settings
 * file. A backup is checked against its manifest before the first file leaves; a backup that fails
 * the check is not sent. A backup without a seal is not sent either (W-1039): the target holds only
 * files it cannot read, and the key stays on this box. Files go one at a time and the manifest goes last, so a folder at the
 * target that holds `manifest.json` is complete. A stopped delivery continues: a file already at
 * the target with the right size and hash is not sent again. Each delivery is one row in
 * backup_events.
 */
class BackupDelivery
{
    public const TARGET_KINDS = ['folder', 'rsync', 's3'];

    /** The largest file one S3 upload request carries. */
    private const S3_MAX_BYTES = 5 * 1073741824;

    public function __construct(private readonly BackupStore $store) {}

    /** False on a database that has no backup tables yet. */
    public function ready(): bool
    {
        return Schema::hasTable('backup_targets') && Schema::hasTable('backup_events');
    }

    public function target(): ?object
    {
        return $this->ready() ? DB::table('backup_targets')->orderByDesc('created_at')->first() : null;
    }

    /** @return array<string, mixed> */
    public function options(object $target): array
    {
        return json_decode((string) ($target->options ?? ''), true) ?: [];
    }

    /**
     * Sets the backup target. $d holds kind, destination, and per kind: port (rsync); endpoint,
     * region, prefix, access_key (s3); secret (the ssh private key, or the s3 secret key).
     * A secret left empty keeps the stored one when the kind is unchanged.
     */
    public function saveTarget(string $userId, array $d): object
    {
        $kind = (string) ($d['kind'] ?? '');
        $destination = trim((string) ($d['destination'] ?? ''));
        $secret = trim((string) ($d['secret'] ?? ''));
        $old = $this->target();
        $options = [];
        $fail = fn (string $field, string $message) => throw ValidationException::withMessages([$field => $message]);
        if ($kind === 'folder') {
            $destination = rtrim(str_replace('\\', '/', $destination), '/');
            $root = rtrim(str_replace('\\', '/', (string) config('backup.root')), '/');
            if ($destination === '' || ! preg_match('#^(/|[A-Za-z]:/)#', $destination.'/') || str_contains($destination, '..')) {
                $fail('destination', __('Give the full path of a folder, for example /mnt/backup.'));
            }
            if ($destination === $root || str_starts_with($destination.'/', $root.'/')) {
                $fail('destination', __('Choose a folder outside the place where this box keeps its own backups.'));
            }
            foreach ([public_path(), storage_path('app/public')] as $served) {
                $served = rtrim(str_replace('\\', '/', $served), '/');
                if ($destination === $served || str_starts_with($destination.'/', $served.'/')) {
                    $fail('destination', __('Choose a folder that this box does not give out on the web.'));
                }
            }
            $secret = '';
        } elseif ($kind === 'rsync') {
            if (! preg_match('#^[A-Za-z0-9_][A-Za-z0-9._-]*@[A-Za-z0-9][A-Za-z0-9.-]*:/[A-Za-z0-9._/-]*$#', $destination) || str_contains($destination, '..')) {
                $fail('destination', __('Write it as user@host:/folder.'));
            }
            $options['port'] = max(1, min(65535, (int) ($d['port'] ?? 22) ?: 22));
        } elseif ($kind === 's3') {
            if (! preg_match('/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/', $destination)) {
                $fail('destination', __('Give the name of the bucket.'));
            }
            $endpoint = rtrim(trim((string) ($d['endpoint'] ?? '')), '/');
            if (! preg_match('#^https?://[A-Za-z0-9.-]+(:\d+)?(/[A-Za-z0-9._/-]*)?$#', $endpoint)) {
                $fail('endpoint', __('Give the address of the storage service, starting with https://.'));
            }
            $prefix = trim((string) ($d['prefix'] ?? ''), '/ ');
            if ($prefix !== '' && ! $this->store->safePath($prefix)) {
                $fail('prefix', __('Use letters, numbers, dots, dashes and slashes for the folder inside the bucket.'));
            }
            $region = trim((string) ($d['region'] ?? '')) ?: 'us-east-1';
            if (! preg_match('/^[a-z0-9-]{1,40}$/', $region)) {
                $fail('region', __('Give the region as the service writes it, for example us-east-1.'));
            }
            $options = ['endpoint' => $endpoint, 'region' => $region, 'prefix' => $prefix];
            $accessKey = trim((string) ($d['access_key'] ?? ''));
            if ($secret !== '' && $accessKey === '') {
                $fail('access_key', __('Give the access key that belongs to the secret key.'));
            }
            if ($secret === '' && ! ($old && $old->kind === 's3' && $old->secret_id)) {
                $fail('secret', __('Give the access key and the secret key of the bucket.'));
            }
            $secret = $secret === '' ? '' : (string) json_encode(['key' => $accessKey, 'secret' => $secret]);
        } else {
            $fail('kind', __('Choose a folder, an rsync destination or a bucket.'));
        }
        $secretId = $old && $old->kind === $kind ? $old->secret_id : null;
        if ($kind === 'folder') {
            $secretId = null;
        } elseif ($secret !== '') {
            if (! Schema::hasTable('user_secrets')) {
                $fail('secret', __('This box has no credential vault yet, so the key cannot be stored.'));
            }
            $secretId = PersonalSecrets::keep($userId, __('Backup target'), 'backup_target', $secret);
        }
        $json = (string) json_encode($options);
        $same = $old && $old->kind === $kind && $old->destination === $destination && (string) $old->options === $json;
        $id = $same ? (string) $old->id : (string) Str::uuid();
        if ($old && $old->secret_id && $old->secret_id !== $secretId && Schema::hasTable('user_secrets')) {
            DB::table('user_secrets')->where('id', $old->secret_id)->where('provider', 'backup_target')->delete();
        }
        DB::table('backup_targets')->where('id', '!=', $id)->delete();
        DB::table('backup_targets')->updateOrInsert(['id' => $id], [
            'kind' => $kind, 'destination' => $destination, 'options' => $json, 'secret_id' => $secretId, 'set_by' => $userId,
            'created_at' => $same ? $old->created_at : now(), 'updated_at' => now(),
        ]);

        return $this->target();
    }

    /** Removes the target and its key in the vault. Backups already at the target are left there. */
    public function clearTarget(): void
    {
        $old = $this->target();
        if ($old && $old->secret_id && Schema::hasTable('user_secrets')) {
            DB::table('user_secrets')->where('id', $old->secret_id)->where('provider', 'backup_target')->delete();
        }
        DB::table('backup_targets')->delete();
    }

    /**
     * Sends the newest backup of $kind to the target.
     *
     * @param  callable(string): void|null  $progress  one line of text per step
     * @return array{status: string, backup?: string, detail?: string}  status is no_target, no_backup, current, done or failed
     */
    public function deliver(string $kind, ?callable $progress = null): array
    {
        $target = $this->target();
        if (! $target) {
            return ['status' => 'no_target'];
        }
        $dir = $this->store->newest($kind);
        if ($dir === null) {
            return ['status' => 'no_backup'];
        }
        $backup = basename($dir);
        $where = ['action' => 'deliver', 'kind' => $kind, 'backup' => $backup, 'target_id' => $target->id];
        $event = DB::table('backup_events')->where($where)->orderByDesc('started_at')->first();
        if ($event && $event->status === 'done') {
            return ['status' => 'current', 'backup' => $backup];
        }
        $files = $this->store->files($dir) ?? [];
        $facts = ['status' => 'running', 'detail' => null, 'files_total' => count($files) + 1, 'files_done' => 0, 'bytes_total' => $this->store->bytes($dir),
            'bytes_done' => 0, 'started_at' => now(), 'finished_at' => null, 'updated_at' => now()];
        $id = $event->id ?? (string) Str::uuid();
        if ($event) {
            DB::table('backup_events')->where('id', $id)->update($facts + ['attempts' => (int) $event->attempts + 1]);
        } else {
            DB::table('backup_events')->insert($where + $facts + ['id' => $id, 'created_at' => now()]);
        }
        $started = microtime(true);
        $total = (float) $facts['bytes_total'];
        $tick = function (int $filesDone, int $bytesDone, string $path) use ($id, $progress, $started, $total, $facts) {
            DB::table('backup_events')->where('id', $id)->update(['files_done' => $filesDone, 'bytes_done' => $bytesDone, 'updated_at' => now()]);
            $progress && $progress(sprintf('%s: file %d of %d, %s', $path, $filesDone, $facts['files_total'], BackupStore::pace($started, $bytesDone, $total)));
        };
        try {
            $problems = $this->store->check($dir);
            if ($problems) {
                throw new \RuntimeException(__('The backup did not pass its check, so it was not sent.').' '.implode(' ', array_slice($problems, 0, 5)));
            }
            $manifest = $this->store->manifest($dir) ?? [];
            if (! BackupSeal::isSealed($manifest)) {
                throw new \RuntimeException(__('This backup has no seal, so it was not sent. The next backup is sealed and is sent then.'));
            }
            // A backup of an earlier key of this box is sealed too. Its signature is checked only when the key is still here.
            $key = BackupSeal::configuredKey();
            if ($key !== null && ($manifest['seal']['key_id'] ?? null) === BackupSeal::keyId($key) && ($why = BackupSeal::checkManifest($manifest, $key)) !== null) {
                throw new \RuntimeException($why);
            }
            match ($target->kind) {
                'folder' => $this->toFolder($target, "$kind/$backup", $dir, $files, $tick),
                'rsync' => $this->toRsync($target, "$kind/$backup", $dir, $files, $tick, $progress),
                's3' => $this->toS3($target, "$kind/$backup", $dir, $files, $tick),
                default => throw new \RuntimeException(__('The backup target has an unknown kind.')),
            };
            DB::table('backup_events')->where('id', $id)->update(['status' => 'done', 'finished_at' => now(), 'updated_at' => now()]);

            return ['status' => 'done', 'backup' => $backup];
        } catch (\Throwable $e) {
            $detail = mb_substr($e->getMessage(), 0, 1000);
            DB::table('backup_events')->where('id', $id)->update(['status' => 'failed', 'detail' => $detail, 'finished_at' => now(), 'updated_at' => now()]);
            // Work row W-0920: a copy that did not reach the second place tells the owner.
            BackupAlerts::report('deliver', $kind, $backup);

            return ['status' => 'failed', 'backup' => $backup, 'detail' => $detail];
        }
    }

    /** Copies into <folder>/<kind>/<backup>. Each file is written beside its name, hashed, then renamed. */
    private function toFolder(object $target, string $sub, string $dir, array $files, callable $tick): void
    {
        $dest = rtrim((string) $target->destination, '/').'/'.$sub;
        if (! is_dir($dest) && ! @mkdir($dest, 0700, true) && ! is_dir($dest)) {
            throw new \RuntimeException(__('The backup folder cannot be reached or written. Check that the disk or share is connected.'));
        }
        $n = 0;
        $bytes = 0;
        foreach ([...array_keys($files), 'manifest.json'] as $path) {
            $from = "$dir/$path";
            $to = "$dest/$path";
            $sha = $files[$path]['sha256'] ?? (string) hash_file('sha256', $from);
            $size = (int) filesize($from);
            if (! (is_file($to) && filesize($to) === $size && hash_equals($sha, (string) hash_file('sha256', $to)))) {
                if (! is_dir(dirname($to)) && ! @mkdir(dirname($to), 0700, true) && ! is_dir(dirname($to))) {
                    throw new \RuntimeException(__('The folder for :path cannot be made at the target.', ['path' => $path]));
                }
                $in = fopen($from, 'rb');
                $out = @fopen("$to.part", 'wb');
                if (! $in || ! $out) {
                    throw new \RuntimeException(__(':path cannot be written at the target.', ['path' => $path]));
                }
                stream_copy_to_stream($in, $out);
                fclose($in);
                fclose($out);
                if (! hash_equals($sha, (string) hash_file('sha256', "$to.part"))) {
                    @unlink("$to.part");
                    throw new \RuntimeException(__(':path did not arrive whole at the target.', ['path' => $path]));
                }
                rename("$to.part", $to);
            }
            $bytes += $size;
            $tick(++$n, $bytes, $path);
        }
    }

    /**
     * Sends with rsync over ssh into <path>/<kind>/<backup>. Only the files the manifest names are
     * sent, so a clear file of a stopped run never leaves. rsync itself skips files that are
     * already there and continues a file that stopped part way. The first contact stores the host's
     * key; a different key later is refused.
     */
    private function toRsync(object $target, string $sub, string $dir, array $files, callable $tick, ?callable $progress): void
    {
        $finder = new ExecutableFinder;
        $rsync = $finder->find('rsync');
        $ssh = $finder->find('ssh');
        if ($rsync === null || $ssh === null) {
            throw new \RuntimeException(__('This box has no rsync or ssh program. Rebuild the app container, or choose a folder as the backup target.'));
        }
        [$login, $path] = explode(':', (string) $target->destination, 2);
        $remote = rtrim($path, '/').'/'.$sub;
        $key = $this->secret($target);
        $keyFile = null;
        if ($key !== null && $key !== '') {
            $keyFile = (string) tempnam(sys_get_temp_dir(), 'bkd');
            chmod($keyFile, 0600);
            file_put_contents($keyFile, rtrim(str_replace("\r", '', $key))."\n");
        }
        $sshArgs = [$ssh, '-p', (string) ($this->options($target)['port'] ?? 22), '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=accept-new',
            '-o', __('UserKnownHostsFile=:value', ['value' => storage_path('app/backup-known-hosts')]), ...($keyFile ? ['-i', $keyFile, '-o', 'IdentitiesOnly=yes'] : [])];
        $shell = implode(' ', array_map('escapeshellarg', $sshArgs));
        try {
            $this->command([...$sshArgs, $login, 'mkdir -p '.escapeshellarg($remote)]);
            $this->command([$rsync, '-a', '--partial', '--info=progress2', '--files-from=-',
                '-e', $shell, "$dir/", "$login:$remote/"], $progress, implode("\n", array_keys($files))."\n");
            $this->command([$rsync, '-a', '-e', $shell, "$dir/manifest.json", "$login:$remote/manifest.json"]);
        } finally {
            $keyFile && @unlink($keyFile);
        }
        $tick(count($files) + 1, $this->store->bytes($dir), 'manifest.json');
    }

    /** Uploads to <bucket>/<prefix>/<kind>/<backup>/ with signed requests. An object already there with the same size and hash is kept. */
    private function toS3(object $target, string $sub, string $dir, array $files, callable $tick): void
    {
        $o = $this->options($target);
        $cred = json_decode((string) $this->secret($target), true);
        if (! is_array($cred) || empty($cred['key']) || empty($cred['secret'])) {
            throw new \RuntimeException(__('The keys of the bucket cannot be opened. Set the backup target again.'));
        }
        $prefix = ($o['prefix'] ?? '') !== '' ? $o['prefix'].'/' : '';
        $n = 0;
        $bytes = 0;
        foreach ([...array_keys($files), 'manifest.json'] as $path) {
            $from = "$dir/$path";
            $sha = $files[$path]['sha256'] ?? (string) hash_file('sha256', $from);
            $size = (int) filesize($from);
            if ($size > self::S3_MAX_BYTES) {
                throw new \RuntimeException(__(':path is larger than 5 GB, the most one upload to a bucket carries. Use a folder or rsync target for this backup.', ['path' => $path]));
            }
            $key = $prefix.$sub.'/'.$path;
            $head = $this->s3('HEAD', $o, $cred, (string) $target->destination, $key, hash('sha256', ''));
            if (! ($head->successful() && (int) $head->header('Content-Length') === $size && $head->header('x-amz-meta-sha256') === $sha)) {
                $body = fopen($from, 'rb');
                $put = $this->s3('PUT', $o, $cred, (string) $target->destination, $key, $sha, ['x-amz-meta-sha256' => $sha], $body);
                is_resource($body) && fclose($body);
                if (! $put->successful()) {
                    throw new \RuntimeException(__('The bucket refused :path (answer :status).', ['path' => $path, 'status' => $put->status()]));
                }
            }
            $bytes += $size;
            $tick(++$n, $bytes, $path);
        }
    }

    /**
     * One request to an S3-compatible service, signed with AWS Signature Version 4, path style.
     *
     * @param  array<string, string>  $extra  more headers to sign and send
     * @param  resource|null  $body
     */
    private function s3(string $method, array $o, array $cred, string $bucket, string $key, string $payloadHash, array $extra = [], $body = null): Response
    {
        $u = parse_url((string) $o['endpoint']) ?: [];
        $host = ($u['host'] ?? '').(isset($u['port']) ? ':'.$u['port'] : '');
        $uri = rtrim((string) ($u['path'] ?? ''), '/').'/'.$bucket.'/'.implode('/', array_map('rawurlencode', explode('/', $key)));
        $now = gmdate('Ymd\THis\Z');
        $day = substr($now, 0, 8);
        $headers = ['host' => $host, 'x-amz-content-sha256' => $payloadHash, 'x-amz-date' => $now] + array_change_key_case($extra);
        ksort($headers);
        $canonicalHeaders = '';
        foreach ($headers as $name => $value) {
            $canonicalHeaders .= $name.':'.trim((string) $value)."\n";
        }
        $signed = implode(';', array_keys($headers));
        $scope = $day.'/'.$o['region'].'/s3/aws4_request';
        $toSign = "AWS4-HMAC-SHA256\n$now\n$scope\n".hash('sha256', implode("\n", [$method, $uri, '', $canonicalHeaders, $signed, $payloadHash]));
        $signingKey = 'AWS4'.$cred['secret'];
        foreach ([$day, $o['region'], 's3', 'aws4_request'] as $part) {
            $signingKey = hash_hmac('sha256', (string) $part, $signingKey, true);
        }
        unset($headers['host']);
        $headers['Authorization'] = __('AWS4-HMAC-SHA256 Credential=:key/:scope, SignedHeaders=:signed, Signature=:value', ['key' => $cred['key'], 'scope' => $scope, 'signed' => $signed, 'value' => hash_hmac('sha256', $toSign, $signingKey)]);
        $request = Http::withHeaders($headers)->connectTimeout(15)->timeout(max(30, (int) config('backup.transfer_timeout', 3000)));
        if ($body !== null) {
            $request = $request->withBody(Utils::streamFor($body), 'application/octet-stream');
        }

        return $request->send($method, ($u['scheme'] ?? 'https').'://'.$host.$uri);
    }

    /** The target's key from the vault, or null. */
    private function secret(object $target): ?string
    {
        if (! $target->secret_id || ! Schema::hasTable('user_secrets')) {
            return null;
        }
        $row = DB::table('user_secrets')->where('id', $target->secret_id)->first();

        return $row ? CredentialVault::open($row) : null;
    }

    /** Runs one program and throws with its error text when it fails. */
    private function command(array $argv, ?callable $progress = null, ?string $input = null): void
    {
        $process = new Process($argv);
        $input !== null && $process->setInput($input);
        $process->setTimeout(max(30, (int) config('backup.transfer_timeout', 3000)));
        $told = 0.0;
        $process->run(function (string $type, string $text) use ($progress, &$told) {
            if ($progress && $type === Process::OUT && microtime(true) - $told >= 5 && ($line = trim((string) strrchr("\r".trim($text), "\r"))) !== '') {
                $told = microtime(true);
                $progress('rsync: '.$line);
            }
        });
        if (! $process->isSuccessful()) {
            throw new \RuntimeException(__(':program failed: :output', ['program' => basename((string) $argv[0]), 'output' => mb_substr(trim($process->getErrorOutput()), 0, 500)]));
        }
    }
}
