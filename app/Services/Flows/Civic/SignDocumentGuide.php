<?php

namespace App\Services\Flows\Civic;

use App\Domain\Engine\ConstitutionalViolation;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Signing\SignatureRequests;
use App\Services\Signing\SignatureSubjects;

/**
 * Row W-1115: the services of the guide sign-document (resources/flows/sign-document.json). Each act is the act of
 * the page "Documents to sign" (SignatureRequests), with the same rights.
 *
 *   paper.waiting  (read) the documents that wait for this person, to sign or to confirm
 *   paper.one      (read) how the chosen document stands, and the page with the document and the signing link
 *   paper.look     asks the signing program if this person has signed
 *   paper.confirm  confirms the signature in the app. This is the act that counts
 *   paper.sendable (read) the agreements and contracts this person can send
 *   paper.send     sends the chosen one for signature
 *   paper.kept     (read) how the documents of this person stand now
 *
 * A document of an organization needs the names of its signers, so it is sent from the page of the organization.
 * The signing link is a secret of the signer: it stands on the page only, never in a run of the guide.
 * Practice: one sample document. Nothing is sent, nothing is saved and nothing is asked over the network.
 */
final class SignDocumentGuide
{
    public const KEYS = [
        'sd_item', 'sd_item_confirm', 'sd_item_sign', 'sd_none_waiting', 'sd_none_sendable', 'sd_from_org', 'sd_gone', 'sd_you_sign', 'sd_you_confirm', 'sd_you_done',
        'sd_signed_of', 'sd_kept_none', 'sd_kept_item', 'sd_open_page', 'sd_sample', 'gate_practice',
    ];

    private const SAMPLE = 'sample-document';

    public function __construct(private readonly SignatureRequests $requests, private readonly SignatureSubjects $subjects) {}

    public function run(string $id, FlowHolder $holder, array $p): array
    {
        if (! $holder->isPerson() || $holder->user === null) {
            return in_array($id, ['paper.look', 'paper.confirm', 'paper.send'], true) ? ['status' => 'refused', 'reason' => __('Sign in first.')] : ['status' => 'read', 'items' => [], 'lines' => []];
        }
        if (Rehearsal::open()) {
            return $this->practice($id);
        }
        $by = $holder->user;
        $chosen = (string) ($p['document'] ?? $p['answers']['pick']['id'] ?? '');

        return match ($id) {
            'paper.waiting' => $this->items(array_map(fn ($r) => ['id' => $r['id'], 'name' => $r['title'], 'line' => ['key' => 'sd_item', 'args' => ['title' => $r['title']]],
                'lines' => [['key' => $r['my']['needs_confirm'] ? 'sd_item_confirm' : 'sd_item_sign']]], $this->requests->waiting($by)), [['key' => 'sd_none_waiting']]),
            'paper.one' => $this->one($this->requests->view($by, $chosen)),
            'paper.look' => $this->look($by, $chosen),
            'paper.confirm' => $this->answered(fn () => $this->requests->confirm($by, $chosen)),
            'paper.sendable' => $this->sendable($by),
            'paper.send' => $this->answered(fn () => $this->requests->send($by, (string) ($p['type'] ?? ''), $chosen)),
            'paper.kept' => $this->kept(array_slice($this->requests->listed($by), 0, 5)),
        };
    }

    private function sendable(\App\Models\User $by): array
    {
        $all = $this->subjects->sendable($by);
        $items = array_values(array_map(fn ($s) => ['id' => $s['id'], 'name' => $s['title'], 'line' => ['key' => 'sd_item', 'args' => ['title' => $s['title']]], 'keep' => ['type' => $s['type']]],
            array_filter($all, fn ($s) => ! $s['people'])));
        $read = $this->items($items, [['key' => 'sd_none_sendable']]);

        return count($items) === count($all) ? $read : ['lines' => [...$read['lines'], ['key' => 'sd_from_org']]] + $read;
    }

    private function look(\App\Models\User $by, string $id): array
    {
        if ($this->requests->view($by, $id) === null) {
            return ['status' => 'refused', 'reason' => __('This document is not there any more.')];
        }
        $this->requests->check($id);
        $r = $this->requests->view($by, $id);
        $me = array_values(array_filter($r['signers'] ?? [], fn ($s) => $s['me']))[0] ?? null;

        return ($me['status'] ?? null) === 'signed' ? ['status' => 'accepted', 'words' => __('The signing program has your signature.')]
            : ['status' => 'refused', 'reason' => $r['problem'] ?? ($r['status'] === 'open' ? __('The signing program does not have your signature yet. Open the document, sign it, and look again.') : $r['words'])];
    }

    private function one(?array $r): array
    {
        if ($r === null) {
            return ['status' => 'read', 'lines' => [['key' => 'sd_gone']]];
        }

        return ['status' => 'read', 'link' => ['href' => SignatureRequests::PAGE, 'key' => 'sd_open_page'], 'lines' => [['key' => 'sd_item', 'args' => ['title' => $r['title']]], self::signed($r),
            ['key' => $r['my']['needs_confirm'] ? 'sd_you_confirm' : ($r['my']['link'] !== null ? 'sd_you_sign' : 'sd_you_done')]]];
    }

    private function kept(array $rows): array
    {
        return ['status' => 'read', 'link' => ['href' => SignatureRequests::PAGE, 'key' => 'sd_open_page'], 'lines' => $rows === [] ? [['key' => 'sd_kept_none']]
            : array_map(fn ($r) => ['key' => 'sd_kept_item', 'args' => ['title' => $r['title'], 'state' => $r['words']]], $rows)];
    }

    private static function signed(array $r): array
    {
        return ['key' => 'sd_signed_of', 'args' => ['done' => count(array_filter($r['signers'], fn ($s) => $s['status'] === 'signed')), 'all' => count($r['signers'])]];
    }

    private function items(array $items, array $none): array
    {
        return $items !== [] ? ['status' => 'read', 'found' => true, 'may_act' => true, 'items' => $items, 'lines' => []]
            : ['status' => 'read', 'found' => false, 'may_act' => false, 'offer_practice' => true, 'why' => 'none', 'items' => [], 'lines' => [...$none, ['key' => 'gate_practice']]];
    }

    /** @param  \Closure(): array{ok: bool, words: string}  $act */
    private function answered(\Closure $act): array
    {
        try {
            $r = $act();
        } catch (ConstitutionalViolation $e) {
            return ['status' => 'refused', 'reason' => $e->getMessage(), 'citation' => $e->citationForAPerson()];
        }

        return $r['ok'] ? ['status' => 'accepted', 'words' => $r['words']] : ['status' => 'refused', 'reason' => $r['words']];
    }

    private function practice(string $id): array
    {
        $title = __('Sample garden share');
        $item = ['id' => self::SAMPLE, 'name' => $title, 'line' => ['key' => 'sd_item', 'args' => ['title' => $title]]];

        return match ($id) {
            'paper.waiting' => $this->items([$item + ['lines' => [['key' => 'sd_item_sign']]]], []),
            'paper.sendable' => $this->items([$item + ['keep' => ['type' => SignatureSubjects::RESIDENT]]], []),
            'paper.one' => ['status' => 'read', 'lines' => [$item['line'], ['key' => 'sd_signed_of', 'args' => ['done' => 1, 'all' => 2]], ['key' => 'sd_sample']]],
            'paper.look' => ['status' => 'accepted', 'words' => __('Practice: the sample document is signed. Nothing was asked.')],
            'paper.confirm' => ['status' => 'accepted', 'words' => __('Practice: the sample signature counts. Nothing was recorded.')],
            'paper.send' => ['status' => 'accepted', 'words' => __('Practice: the sample document is out for signature. Nothing was sent.')],
            'paper.kept' => ['status' => 'read', 'lines' => [['key' => 'sd_kept_item', 'args' => ['title' => $title, 'state' => __('Waiting for signatures.')]]]],
        };
    }
}
