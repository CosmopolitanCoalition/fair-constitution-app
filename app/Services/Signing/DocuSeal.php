<?php

namespace App\Services\Signing;

use App\Services\Integrations\Integrations;
use App\Services\Signing\Paper\SignatureSheet;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Row W-1115: the calls to one DocuSeal. It holds a client that carries the key, so no caller sees the key.
 * Each problem is one short code (PROBLEMS); no answer of DocuSeal is shown to a person or kept.
 *
 * Free edition: POST /submissions with the number of the signature sheet. Paid key: POST /submissions/pdf with
 * the whole document. Reading, the files and the end of a request are the same in both.
 */
final class DocuSeal
{
    public const PROBLEMS = ['no_answer', 'refused_key', 'not_there', 'refused', 'no_sheet', 'wrong_sheet', 'no_places', 'bad_file'];

    /** The most bytes of one file that comes back. */
    public const MOST_BYTES = 50 * 1048576;

    /** Why the last call failed, or null. */
    public ?string $problem = null;

    public function __construct(private readonly PendingRequest $client, private readonly string $api) {}

    /**
     * Sends the signature sheet for signing.
     *
     * @param  list<array<string, mixed>>  $people  the signers as DocuSeal takes them
     * @return array{id: string, people: array<int, array<string, mixed>>}|null
     */
    public function sendSheet(int $template, array $people): ?array
    {
        if (! $this->prepareSheet($template)) {
            return null;
        }

        return $this->sent($this->call('post', '/submissions', ['template_id' => $template, 'send_email' => false, 'order' => 'random', 'submitters' => $people]), count($people));
    }

    /** Sends the whole document. A paid key only. The places to sign are text marks on its last page. */
    public function sendWhole(string $name, string $pdf, array $people): ?array
    {
        return $this->sent($this->call('post', '/submissions/pdf', ['name' => $name, 'send_email' => false, 'order' => 'random',
            'documents' => [['name' => 'document', 'file' => base64_encode($pdf)]], 'submitters' => $people]), count($people));
    }

    /** Is this template the signature sheet of the app? The first time, the app sets its places. Another template is never changed. */
    public function prepareSheet(int $template): bool
    {
        $t = $this->call('get', '/templates/'.$template);
        if ($t === null) {
            $this->problem = $this->problem === 'not_there' ? 'no_sheet' : $this->problem;

            return false;
        }
        if (($t['external_id'] ?? null) === SignatureSheet::MARK && ($t['fields'] ?? []) !== []) {
            return true;
        }
        $page = $t['schema'][0] ?? null;
        $file = pathinfo((string) ($page['name'] ?? $t['documents'][0]['filename'] ?? ''), PATHINFO_BASENAME);
        if (! is_string($page['attachment_uuid'] ?? null) || count($t['schema']) !== 1 || ! str_starts_with($file, SignatureSheet::FILE)) {
            $this->problem = 'wrong_sheet';

            return false;
        }

        return $this->call('put', '/templates/'.$template, SignatureSheet::arrange($page['attachment_uuid'])) !== null;
    }

    /** The request as it stands now, or null. */
    public function read(string $id): ?array
    {
        return $this->call('get', '/submissions/'.rawurlencode($id));
    }

    /** Ends the request. True also when DocuSeal no longer has it. */
    public function end(string $id): bool
    {
        return $this->call('delete', '/submissions/'.rawurlencode($id)) !== null || $this->problem === 'not_there';
    }

    /** The bytes of a PDF that DocuSeal offers, or null. The key is not sent with this call: the link is enough. */
    public function file(?string $url): ?string
    {
        $this->problem = 'bad_file';
        $url = $url === null ? null : $this->here($url);
        if ($url === null) {
            return null;
        }
        try {
            $r = Http::timeout(120)->withOptions(['allow_redirects' => ['max' => 3, 'on_redirect' => function ($from, $answer, $to) {
                if (! Integrations::safeUrl((string) $to)) {
                    throw new \RuntimeException('address');
                }
            }], 'progress' => function ($total, $done) {
                if (max($total, $done) > self::MOST_BYTES) {
                    throw new \RuntimeException('size');
                }
            }])->get($url);
        } catch (\Throwable) {
            return null;
        }
        $body = $r->successful() ? $r->body() : '';
        if (! str_starts_with($body, '%PDF') || strlen($body) > self::MOST_BYTES) {
            return null;
        }
        $this->problem = null;

        return $body;
    }

    /** The signed PDF of a request that is complete. */
    public function signedUrl(string $id, array $submission): ?string
    {
        $given = $submission['documents'][0]['url'] ?? $this->call('get', '/submissions/'.rawurlencode($id).'/documents')['documents'][0]['url'] ?? null;

        return is_string($given) ? $given : null;
    }

    /**
     * Where this box reads a file. DocuSeal writes its own public address into a link. This box asks at the address
     * of the API instead, which it reaches already. The paid service keeps its files at another name of its own.
     */
    private function here(string $url): ?string
    {
        $host = (string) parse_url($this->api, PHP_URL_HOST);
        if (in_array($host, ['api.docuseal.com', 'api.docuseal.eu'], true)) {
            return str_starts_with($url, 'https://') && Integrations::safeUrl($url) ? $url : null;
        }
        $path = parse_url($url, PHP_URL_PATH);
        $query = parse_url($url, PHP_URL_QUERY);
        $base = preg_replace('#/api$#', '', rtrim($this->api, '/'));

        return is_string($path) && str_starts_with($path, '/') ? $base.$path.(is_string($query) ? '?'.$query : '') : null;
    }

    /** One id for the request and one row for each signer, in the order they were sent. */
    private function sent(?array $answer, int $people): ?array
    {
        if ($answer === null) {
            return null;
        }
        $rows = array_values((array) ($answer['submitters'] ?? $answer));
        $id = (string) ($answer['id'] ?? $rows[0]['submission_id'] ?? '');
        $by = [];
        foreach ($rows as $row) {
            if (is_array($row) && preg_match('/^Signer (\d+)$/', (string) ($row['role'] ?? ''), $m) === 1 && is_string($row['slug'] ?? null)) {
                $by[(int) $m[1]] = $row;
            }
        }
        // The paid service says which places it found. A document with no place for a signer is not signed by him.
        $places = array_filter((array) ($answer['fields'] ?? []), fn ($f) => ($f['type'] ?? '') === 'signature');
        if ($id === '' || count($by) !== $people || (isset($answer['fields']) && count($places) !== $people)) {
            if ($id !== '') {
                $this->end($id);
            }
            $this->problem = 'no_places';

            return null;
        }

        return ['id' => $id, 'people' => $by];
    }

    private function call(string $verb, string $path, array $data = []): ?array
    {
        $this->problem = null;
        try {
            /** @var Response $r */
            $r = (clone $this->client)->timeout(90)->withOptions(['allow_redirects' => ['max' => 3, 'strict' => true, 'on_redirect' => function ($from, $answer, $to) {
                // The key is in a header, so a call never follows to another computer.
                if (strcasecmp($from->getUri()->getHost(), $to->getHost()) !== 0 || ($from->getUri()->getScheme() === 'https' && $to->getScheme() !== 'https')) {
                    throw new ConnectionException('address');
                }
            }]])->{$verb}($path, $data);
        } catch (ConnectionException) {
            $this->problem = 'no_answer';

            return null;
        }
        if ($r->successful() && is_array($r->json())) {
            return $r->json();
        }
        $this->problem = match (true) {
            in_array($r->status(), [401, 403], true) => 'refused_key',
            $r->status() === 404 => 'not_there',
            $r->serverError() => 'no_answer',
            default => 'refused',
        };

        return null;
    }
}
