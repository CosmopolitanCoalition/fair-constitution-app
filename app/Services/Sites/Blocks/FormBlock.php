<?php

namespace App\Services\Sites\Blocks;

use App\Services\Sites\SiteContext;
use App\Services\Sites\SiteRefused;

/**
 * W-1049: a form on a site page: a contact form, a request form or a short survey. The owner sets
 * the fields. A visitor fills them in and sends them; the entry is kept for the owner (SiteForms).
 * The form posts to this node only.
 */
class FormBlock extends BaseBlock
{
    /** 'place' (W-1050): the person chooses one of the existing places of this box (SiteToolkits::places). */
    public const TYPES = ['text', 'email', 'phone', 'long', 'choice', 'place'];

    public const MAX_FIELDS = 12;

    public const MAX_OPTIONS = 12;

    /** The most characters a visitor writes in one field of each type. */
    public const LIMITS = ['text' => 200, 'email' => 200, 'phone' => 40, 'long' => 4000, 'choice' => 80, 'place' => 36];

    public function kind(): string
    {
        return 'form';
    }

    public function clean(array $input, SiteContext $ctx): array
    {
        $raw = is_array($input['fields'] ?? null) ? array_values($input['fields']) : [];
        if (count($raw) === 0) {
            throw new SiteRefused(__('Add a field to the form.'));
        }
        if (count($raw) > self::MAX_FIELDS) {
            throw new SiteRefused(trans_choice('{1} A form holds up to :max_fields field.|[2,*] A form holds up to :max_fields fields.', self::MAX_FIELDS, ['max_fields' => self::MAX_FIELDS]));
        }
        $fields = [];
        $used = [];
        foreach ($raw as $i => $f) {
            $f = is_array($f) ? $f : [];
            $type = in_array($f['type'] ?? null, self::TYPES, true) ? (string) $f['type'] : 'text';
            $label = $this->line($f, 'label', 80, __('Field :count needs a label.', ['count' => $i + 1]));
            $id = is_string($f['id'] ?? null) && preg_match('/^[a-z0-9]{1,12}$/', $f['id']) === 1 && ! isset($used[$f['id']]) ? $f['id'] : '';
            for ($n = $i + 1; $id === ''; $n++) {
                $id = isset($used['f'.$n]) ? '' : 'f'.$n;
            }
            $used[$id] = true;
            $options = [];
            if ($type === 'choice') {
                foreach (array_slice(is_array($f['options'] ?? null) ? array_values($f['options']) : [], 0, self::MAX_OPTIONS) as $o) {
                    $o = $this->line(['o' => $o], 'o', self::LIMITS['choice']);
                    if ($o !== '' && ! in_array($o, $options, true)) {
                        $options[] = $o;
                    }
                }
                if (count($options) < 2) {
                    throw new SiteRefused(__('The choice ":label" needs two answers or more.', ['label' => $label]));
                }
            }
            // W-1050: which part of the parcel address the field is. Only a toolkit request uses it.
            $part = ! empty($input['toolkit']) && in_array($f['part'] ?? null, \App\Services\Sites\Toolkit\ToolkitParcel::FIELD_PARTS, true) && $type !== 'place' ? ['part' => (string) $f['part']] : [];
            $fields[] = ['id' => $id, 'label' => $label, 'type' => $type, 'required' => ! empty($f['required']), 'options' => $options] + $part;
        }

        // W-1050: the owner marks one form as the toolkit request. It needs one place field, and this box needs a place list.
        $toolkit = ! empty($input['toolkit']);
        $placeFields = count(array_filter($fields, fn ($f) => $f['type'] === 'place'));
        if ($placeFields > 1) {
            throw new SiteRefused(__('A form holds one place field.'));
        }
        if ($toolkit && $placeFields !== 1) {
            throw new SiteRefused(__('A toolkit request needs one field of the type "Place".'));
        }
        if ($placeFields === 1 && app(\App\Services\Sites\SiteToolkits::class)->places() === []) {
            throw new SiteRefused(__('This box has no list of places yet. A place field needs the map of this box.'));
        }

        return ($toolkit ? ['toolkit' => true] : []) + [
            'title' => $this->line($input, 'title', 120, __('Give the form a title.')),
            'intro' => $this->line($input, 'intro', 300),
            'button' => $this->line($input, 'button', 40) ?: __('Send'),
            'thanks' => $this->line($input, 'thanks', 200) ?: __('Thank you. Your message was sent.'),
            'fields' => $fields,
        ];
    }

    public function present(array $data, SiteContext $ctx): ?array
    {
        $fields = array_values(array_filter((array) ($data['fields'] ?? []), fn ($f) => is_array($f) && ($f['label'] ?? '') !== '' && ($f['id'] ?? '') !== ''));
        if ($fields === []) {
            return null;
        }
        $hasPlace = in_array('place', array_column($fields, 'type'), true);

        return [
            // W-1050: the places of a place field: id and name of existing place rows.
            'places' => $hasPlace ? array_map(fn ($p) => ['id' => $p['id'], 'name' => $p['name']], app(\App\Services\Sites\SiteToolkits::class)->places()) : [],
            'title' => (string) ($data['title'] ?? ''), 'intro' => (string) ($data['intro'] ?? ''),
            'button' => (string) ($data['button'] ?? __('Send')), 'thanks' => (string) ($data['thanks'] ?? ''),
            'fields' => array_map(fn ($f) => [
                'id' => (string) $f['id'], 'label' => (string) $f['label'], 'type' => in_array($f['type'] ?? '', self::TYPES, true) ? (string) $f['type'] : 'text',
                'required' => ! empty($f['required']), 'options' => array_values(array_filter((array) ($f['options'] ?? []), 'is_string')),
                'max' => self::LIMITS[in_array($f['type'] ?? '', self::TYPES, true) ? $f['type'] : 'text'],
            ], $fields),
            // SiteForms::decorate() fills these in for the page that shows the form.
            'toolkit' => ! empty($data['toolkit']), 'asked' => false, 'request' => null,
            'action' => null, 'stamp' => '', 'state' => '', 'problem' => '', 'preview' => $ctx->preview,
        ];
    }
}
