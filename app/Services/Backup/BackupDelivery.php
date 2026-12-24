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
 * A target is one of: an attached drive (BackupDrive: one folder of our own on it, found by the id of
 * the drive), a folder (a mounted disk or share), an rsync-over-ssh destination on another box, or an
 * S3-compatible bucket. A key for the target is kept in the credential vault, never in a settings
 * file. A backup is checked against its manifest before the first file leaves; a backup that fails
 * the check is not sent. A backup without a seal is not sent either (W-1039): the target holds only
 * files it cannot read, and the key stays on this box. Files go one at a time and the manifest goes last, so a folder at the
 * target that holds `manifest.json` is complete. A stopped delivery continues: a file already at
 * the target with the right size and hash is not sent again. Each delivery is one row in
 * backup_events. After a good delivery the copies that are older than the plan keeps are removed
 * there (BackupPlans::outdated). A bucket keeps every copy.
 */
class BackupDelivery
{
    public const TARGET_KINDS = ['drive', 'folder', 'rsync', 's3'];

    /** The largest file one S3 upload request carries. */
    private const S3_MAX_BYTES = 5 * 1073741824;

    public function __construct(private readonly BackupStore $store, private readonly BackupDrive $drive, private readonly PlaceWriter $writer, private readonly BackupPlans $plans) {}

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
     * Sets the backup target. $d holds kind, destination (for a drive: its id), and per kind: port (rsync); endpoint,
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
        if ($kind === 'drive') {
            $seen = $this->drive->state();
            $found = array_values(array_filter($seen['drives'], fn ($d) => $d['uuid'] === $destination));
            if ($seen['helper'] !== 'running') {
                $fail('destination', $this->drive->why($destination));
            }
            if ($found === []) {
                $fail('destination', __('Choose a drive from the list. Plug it in first.'));
            }
            $options = ['folder' => $this->drive->folder(), 'label' => $found[0]['label'], 'format' => $found[0]['format']];
            $secret = '';
        } elseif ($kind === 'folder') {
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
            $fail('kind', __('Choose an attached drive, a folder, another computer or a bucket.'));
        }
        $secretId = $old && $old->kind === $kind ? $old->secret_id : null;
        if (in_array($kind, ['drive', 'folder'], true)) {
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
        if ($kind === 'drive') {
            $this->drive->choose($destination);
        } elseif ($old && $old->kind === 'drive') {
            $this->drive->choose(null);
        }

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
        $old && $old->kind === 'drive' && $this->drive->choose(null);
    }

    /** The folder of the target when this box can read it as a folder now, else null. */
    public function readable(): ?string
    {
        $target = $this->target();

        return match ($target?->kind) {
            'drive' => $this->drive->path((string) $target->destination),
            'folder' => is_dir((string) $target->destination) ? rtrim((string) $target->destination, '/') : null,
            default => null,
        };
    }

    /**
     * Sends the newest backup of $kind to the target.
     *
     * @param  callable(string): void|null  $progress  one line of text per step
     * @return array{status: string, backup?: string, detail?: string}  status is no_target, no_backup, current, absent, done or failed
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
        // A drive that is not there: nothing is written and nothing is read. The page says so, and the owner is told once a day.
        if ($target->kind === 'drive' && $this->drive->path((string) $target->destination) === null) {
            return $this->absent($kind, $backup, $target, $event);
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
                'drive' => $this->toFolder($this->drivePath($target), "$kind/$backup", $dir, $files, $tick, fn () => $this->drivePath($target)),
                'folder' => $this->toFolder(rtrim((string) $target->destination, '/'), "$kind/$backup", $dir, $files, $tick),
                'rsync' => $this->toRsync($target, "$kind/$backup", $dir, $files, $tick, $progress),
                's3' => $this->toS3($target, "$kind/$backup", $dir, $files, $tick),
                default => throw new \RuntimeException(__('The backup target has an unknown kind.')),
            };
            DB::table('backup_events')->where('id', $id)->update(['status' => 'done', 'finished_at' => now(), 'updated_at' => now()]);
            // The copy is there. A fault while old copies are removed does not change that.
            rescue(fn () => $this->tidy($target, $kind, $backup), null, false);

            return ['status' => 'done', 'backup' => $backup];
        } catch (\Throwable $e) {
            $detail = mb_substr($e->getMessage(), 0, 1000);
            DB::table('backup_events')->where('id', $id)->update(['status' => 'failed', 'detail' => $detail, 'finished_at' => now(), 'updated_at' => now()]);
            // Work row W-0920: a copy that did not reach the second place tells the owner.
            BackupAlerts::report('deliver', $kind, $backup);

            return ['status' => 'failed', 'backup' => $backup, 'detail' => $detail];
        }
    }

    /** The chosen drive is not there. One row says so for this backup, and one alert a day tells the owner. */
    private function absent(string $kind, string $backup, object $target, ?object $event): array
    {
        $why = $this->drive->why((string) $target->destination);
        $row = ['status' => 'failed', 'detail' => $why, 'finished_at' => now(), 'updated_at' => now()];
        if ($event) {
            DB::table('backup_events')->where('id', $event->id)->update($row);
        } else {
            DB::table('backup_events')->insert($row + ['id' => (string) Str::uuid(), 'action' => 'deliver', 'kind' => $kind, 'backup' => $backup, 'target_id' => $target->id,
                'started_at' => now(), 'created_at' => now()]);
        }
        $this->drive->resting() || rescue(fn () => app(BackupAlerts::class)->driveAbsent($why), null, false);

        return ['status' => 'absent', 'backup' => $backup, 'detail' => $why];
    }

    private function drivePath(object $target): string
    {
        return $this->drive->path((string) $target->destination) ?? throw new \RuntimeException($this->drive->why((string) $target->destination));
    }

    /**
     * Copies into <folder>/<kind>/<backup>. Each file is written beside its name in bounded pieces,
     * hashed, then renamed (PlaceWriter). Only this folder is made and read: nothing else at the
     * place is listed. $still is asked again and again while the copy runs. It throws when the drive
     * was unplugged or the owner let it go, so the copy stops and goes on there the next time.
     */
    private function toFolder(string $base, string $sub, string $dir, array $files, callable $tick, ?callable $still = null): void
    {
        $dest = $base.'/'.$sub;
        if (! is_dir($dest) && ! @mkdir($dest, 0700, true) && ! is_dir($dest)) {
            throw new \RuntimeException(__('The backup folder cannot be reached or written. Check that the disk or share is connected.'));
        }
        $all = [...array_keys($files), 'manifest.json'];
        $there = [];
        $need = 0;
        foreach ($all as $path) {
            $size = (int) filesize("$dir/$path");
            $there[$path] = $this->writer->has("$dest/$path", $size, $files[$path]['sha256'] ?? (string) hash_file('sha256', "$dir/$path"));
            $need += $there[$path] ? 0 : max(0, $size - (int) @filesize("$dest/$path.part"));
        }
        $free = @disk_free_space($dest);
        if ($free !== false && $free < $need) {
            throw new \RuntimeException(__('The second place is full. This copy needs :need MB and :free MB are free. Keep fewer copies there, or use a larger disk.',
                ['need' => (int) ceil($need / 1048576), 'free' => (int) floor($free / 1048576)]));
        }
        $n = 0;
        $bytes = 0;
        foreach ($all as $path) {
            $from = "$dir/$path";
            $size = (int) filesize($from);
            if (! $there[$path]) {
                $still && $still();
                $told = microtime(true);
                $this->writer->put($from, "$dest/$path", $files[$path]['sha256'] ?? (string) hash_file('sha256', $from), function (int $at) use (&$told, $tick, $n, $bytes, $path, $still) {
                    if (microtime(true) - $told >= 5) {
                        $still && $still();
                        $told = microtime(true);
                        $tick($n, $bytes + $at, $path);
                    }
                });
            }
            $bytes += $size;
            $tick(++$n, $bytes, $path);
        }
    }

    /**
     * Removes the copies of one kind that are older than the plan keeps. In a folder or on a drive only
     * names that are a backup time are touched. On another computer the names come from the record of
     * the deliveries, so nothing there is listed. A bucket is left alone.
     */
    private function tidy(object $target, string $kind, string $newest): void
    {
        $days = $this->plans->keepDays($kind, (string) $target->kind);
        if ($days <= 0 || ! in_array($target->kind, ['drive', 'folder', 'rsync'], true)) {
            return;
        }
        if ($target->kind !== 'rsync') {
            $base = ($target->kind === 'drive' ? $this->drivePath($target) : rtrim((string) $target->destination, '/')).'/'.$kind;
            $names = array_filter(@scandir($base) ?: [], fn ($n) => BackupPlans::name($n));
            $whole = array_filter($names, fn ($n) => is_file("$base/$n/manifest.json"));
            // A copy that never got its manifest and is older than the newest one is a stopped delivery. No run goes on with it.
            $gone = [...$this->plans->outdated($whole, $days), ...array_filter($names, fn ($n) => ! in_array($n, $whole, true) && $n < $newest)];
            foreach ($gone as $name) {
                // The manifest goes first: a copy that is half removed is not taken for a whole one.
                @unlink("$base/$name/manifest.json");
                $this->store->remove("$base/$name");
            }
        } else {
            if (! Schema::hasColumn('backup_events', 'removed_at')) {
                return;
            }
            $sent = DB::table('backup_events')->where(['action' => 'deliver', 'kind' => $kind, 'status' => 'done', 'target_id' => $target->id])->whereNull('removed_at');
            $gone = $this->plans->outdated((clone $sent)->pluck('backup')->map(fn ($n) => (string) $n)->all(), $days);
            if ($gone === []) {
                return;
            }
            $base = rtrim(explode(':', (string) $target->destination, 2)[1], '/').'/'.$kind;
            $this->overSsh($target, fn (array $ssh, string $login) => array_map(
                fn (array $some) => $this->command([...$ssh, $login, 'rm -rf -- '.implode(' ', array_map(fn ($n) => escapeshellarg("$base/$n"), $some))]), array_chunk($gone, 50)));
            $sent->whereIn('backup', $gone)->update(['removed_at' => now()]);

            return;
        }
        if ($gone !== [] && Schema::hasColumn('backup_events', 'removed_at')) {
            foreach (array_chunk($gone, 500) as $some) {
                DB::table('backup_events')->where(['action' => 'deliver', 'kind' => $kind, 'target_id' => $target->id])->whereIn('backup', $some)->update(['removed_at' => now()]);
            }
        }
    }

    /**
     * Calls $work with the ssh command line of the target and its login. The key is in a file only
     * while $work runs.
     *
     * @param  callable(list<string>, string): mixed  $work
     */
    private function overSsh(object $target, callable $work): void
    {
        $ssh = (new ExecutableFinder)->find('ssh');
        if ($ssh === null) {
            throw new \RuntimeException(__('This box has no rsync or ssh program. Rebuild the app container, or choose a folder as the backup target.'));
        }
        $key = $this->secret($target);
        $keyFile = null;
        if ($key !== null && $key !== '') {
            $keyFile = (string) tempnam(sys_get_temp_dir(), 'bkd');
            chmod($keyFile, 0600);
            file_put_contents($keyFile, rtrim(str_replace("\r", '', $key))."\n");
        }
        try {
            $work([$ssh, '-p', (string) ($this->options($target)['port'] ?? 22), '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=accept-new',
                '-o', __('UserKnownHostsFile=:value', ['value' => storage_path('app/backup-known-hosts')]), ...($keyFile ? ['-i', $keyFile, '-o', 'IdentitiesOnly=yes'] : [])],
                explode(':', (string) $target->destination, 2)[0]);
        } finally {
            $keyFile && @unlink($keyFile);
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
        $rsync = (new ExecutableFinder)->find('rsync');
        if ($rsync === null) {
            throw new \RuntimeException(__('This box has no rsync or ssh program. Rebuild the app container, or choose a folder as the backup target.'));
        }
        $remote = rtrim(explode(':', (string) $target->destination, 2)[1], '/').'/'.$sub;
        $this->overSsh($target, function (array $ssh, string $login) use ($rsync, $remote, $dir, $files, $progress) {
            $shell = implode(' ', array_map('escapeshellarg', $ssh));
            $this->command([...$ssh, $login, 'mkdir -p '.escapeshellarg($remote)]);
            $this->command([$rsync, '-a', '--partial', '--info=progress2', '--files-from=-',
                '-e', $shell, "$dir/", "$login:$remote/"], $progress, implode("\n", array_keys($files))."\n");
            $this->command([$rsync, '-a', '-e', $shell, "$dir/manifest.json", "$login:$remote/manifest.json"]);
        });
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
