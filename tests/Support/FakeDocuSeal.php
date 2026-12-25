<?php

namespace Tests\Support;

use App\Services\Signing\Paper\SignatureSheet;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Row W-1115: a small stand-in for DocuSeal, with the answers that were read from the real program (version 2.3.5)
 * and from the pages about its API. A test signs with sign(). Nothing leaves the computer.
 */
final class FakeDocuSeal
{
    /** @var list<array{0: string, 1: string, 2: array}> each call to the API: verb, path, body */
    public array $calls = [];

    /** @var array<int, array> */
    public array $submissions = [];

    /** ok, down (no answer), refused (the key), html (another program) */
    public string $mode = 'ok';

    public array $template;

    public string $signed = "%PDF-1.4\nsigned\n%%EOF";

    public bool $places = true;

    /** Runs one time while a document is taken. */
    public ?\Closure $during = null;

    /** Runs one time while a file is fetched. */
    public ?\Closure $duringFile = null;

    public function __construct(private readonly string $key)
    {
        $this->template = ['id' => 7, 'name' => 'sheet', 'external_id' => null, 'schema' => [['name' => SignatureSheet::FILE, 'attachment_uuid' => 'page-1']], 'fields' => [], 'submitters' => []];
        Http::preventStrayRequests();
        Http::fake(fn (Request $r) => $this->answer($r));
    }

    /** The signer at this place signs. When everybody has signed, the files are there. */
    public function sign(string $id, int $number, string $state = 'completed'): void
    {
        $s = &$this->submissions[(int) $id];
        $s['submitters'][$number - 1][$state.'_at'] = now()->toIso8601String();
        $s['submitters'][$number - 1]['status'] = $state;
        if ($state === 'declined') {
            $s['status'] = 'declined';
        } elseif (array_filter($s['submitters'], fn ($p) => ($p['completed_at'] ?? null) === null) === []) {
            $s['status'] = 'completed';
            $s['documents'] = [['name' => 'document', 'url' => 'https://docuseal.example.org/file/signed.pdf']];
            $s['audit_log_url'] = 'https://docuseal.example.org/file/audit.pdf';
        }
    }

    public function count(string $verb, string $part = ''): int
    {
        return count(array_filter($this->calls, fn ($c) => $c[0] === $verb && str_contains($c[1], $part)));
    }

    private function answer(Request $r): mixed
    {
        $path = (string) preg_replace('#^/api#', '', (string) parse_url($r->url(), PHP_URL_PATH));
        if ($this->mode === 'down') {
            throw new ConnectionException('down');
        }
        if (str_starts_with($path, '/file/')) {
            [$during, $this->duringFile] = [$this->duringFile, null];
            $during === null ?: $during();
            $this->calls[] = ['FILE', $r->url(), $r->hasHeader('X-Auth-Token') ? ['key' => true] : []];

            return Http::response(str_contains($path, 'signed') ? $this->signed : "%PDF-1.4\naudit\n%%EOF");
        }
        $this->calls[] = [$r->method(), $path, $r->data()];
        if ($this->mode === 'refused' || ($r->header('X-Auth-Token')[0] ?? '') !== $this->key) {
            return Http::response(['error' => 'Not authenticated'], 401);
        }
        if ($path === '/templates') {
            return Http::response(['data' => [['id' => $this->template['id'], 'name' => $this->template['name']]], 'pagination' => ['count' => 1, 'next' => null, 'prev' => null]]);
        }
        if (preg_match('#^/templates/(\d+)$#', $path, $m) === 1) {
            if ((int) $m[1] !== $this->template['id']) {
                return Http::response(['error' => 'Not found'], 404);
            }
            if ($r->method() === 'PUT') {
                $this->template = $r->data() + $this->template;
            }

            return Http::response($this->template);
        }
        if ($path === '/submissions' || $path === '/submissions/pdf') {
            $id = count($this->submissions) + 41;
            [$during, $this->during] = [$this->during, null];
            $during === null ?: $during();
            $people = [];
            foreach ($r->data()['submitters'] as $i => $p) {
                $people[] = ['id' => $id * 10 + $i, 'submission_id' => $id, 'slug' => 'slug'.$id.'x'.($i + 1), 'role' => $p['role'], 'status' => 'awaiting', 'embed_src' => 'https://docuseal.example.org/s/slug'.$id.'x'.($i + 1)];
            }
            $this->submissions[$id] = ['id' => $id, 'status' => 'pending', 'submitters' => $people, 'documents' => [], 'audit_log_url' => null, 'archived_at' => null];

            return Http::response($path === '/submissions' ? $people : ['id' => $id, 'submitters' => $people, 'fields' => $this->places ? array_map(fn ($p) => ['type' => 'signature', 'name' => $p['role']], $people) : []]);
        }
        if (preg_match('#^/submissions/(\d+)$#', $path, $m) === 1 && isset($this->submissions[(int) $m[1]])) {
            if ($r->method() === 'DELETE') {
                $this->submissions[(int) $m[1]]['archived_at'] = now()->toIso8601String();

                return Http::response(['id' => (int) $m[1], 'archived_at' => now()->toIso8601String()]);
            }

            return Http::response($this->submissions[(int) $m[1]]);
        }

        return Http::response(['error' => 'Not found'], 404);
    }
}
