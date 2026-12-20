<?php

namespace App\Services\Node;

/**
 * W-0497 - the name server of this box. It answers DNS questions about the zone of this box.
 *
 * The records are the ones ZoneData makes. This class reads one DNS question in the standard
 * wire form (RFC 1035) and writes the answer in the same form:
 *
 *   a name of this box            the records of the asked type, marked as the answer of the zone holder
 *   a name at or below a child    a referral: the name server of the child and its address (the delegation)
 *   a name a relayed box holds    the address of this box (the relay)
 *   a place below this box that no other box holds
 *                                 the address of this box. A box serves the places below its name
 *                                 that no child box holds (the rule of BoxResolver), so the whole
 *                                 tree of a box resolves on that box.
 *   a name outside the zone       refused
 *
 * The zone answers under every mesh root of this node. The class holds no socket. The command
 * node:zone-serve listens and hands each question to answer().
 */
class ZoneAnswers
{
    public const TYPES = ['A' => 1, 'NS' => 2, 'SOA' => 6, 'MX' => 15, 'TXT' => 16, 'AAAA' => 28, 'SRV' => 33, 'NAPTR' => 35];

    private const ANY = 255;

    private const RCODE_OK = 0;

    private const RCODE_FORMAT = 1;

    private const RCODE_NO_NAME = 3;

    private const RCODE_NOT_BUILT = 4;

    private const RCODE_REFUSED = 5;

    /** The longest answer over UDP when the asker names no larger size. */
    private const UDP_SIZE = 512;

    /** For how many seconds the records of the zone are reused. 0: every question reads the zone again. */
    private int $holdSeconds = 0;

    /** @var array{at: float, records: list<array<string, mixed>>, serial: int, ttl: int, origins: list<string>}|null */
    private ?array $held = null;

    public function __construct(private readonly ZoneData $zone) {}

    /**
     * The listening command asks for the zone to be reused for a few seconds, so many questions
     * cost one read of the database. A change on the page shows after that time.
     */
    public function hold(int $seconds): void
    {
        $this->holdSeconds = max(0, min(300, $seconds));
        $this->held = null;
    }

    /** @return array{at: float, records: list<array<string, mixed>>, serial: int, ttl: int, origins: list<string>} */
    private function zone(): array
    {
        if ($this->held !== null && $this->holdSeconds > 0 && microtime(true) - $this->held['at'] < $this->holdSeconds) {
            return $this->held;
        }
        $origins = [];
        $roots = array_values(array_filter((array) config('cga.reach.mesh_roots', []), fn ($r) => is_string($r) && $r !== ''));
        foreach ($roots === [] ? [null] : $roots as $root) {
            $origin = $this->zone->origin($root);
            if ($origin !== null && ! in_array($origin, $origins, true)) {
                $origins[] = $origin;
            }
        }

        return $this->held = ['at' => microtime(true), 'records' => $origins === [] ? [] : $this->zone->records(),
            'serial' => $origins === [] ? 1 : $this->zone->serial(), 'ttl' => $this->zone->ttl(), 'origins' => $origins];
    }

    /** Every full name this zone answers under: the tree name with each mesh root. */
    public function origins(): array
    {
        return $this->zone()['origins'];
    }

    /**
     * Looks one name up in the zone. The answer is plain data; answer() writes it in the wire form.
     *
     * @return array{code: string, origin: ?string, answers: list<array{name: string, type: string, value: string}>, authority: list<array{name: string, type: string, value: string}>, extra: list<array{name: string, type: string, value: string}>}
     *                                                                                                                                                                                                                                                          code is one of: answer, referral, no_data, no_name, refused
     */
    public function lookup(string $name, string $type = 'A'): array
    {
        $name = strtolower(rtrim(trim($name), '.'));
        $type = strtoupper($type);
        $empty = ['code' => 'refused', 'origin' => null, 'answers' => [], 'authority' => [], 'extra' => []];

        $zone = $this->zone();
        $origin = null;
        foreach ($zone['origins'] as $candidate) {
            if (($name === $candidate || str_ends_with($name, '.'.$candidate)) && ($origin === null || strlen($candidate) > strlen($origin))) {
                $origin = $candidate;
            }
        }
        if ($origin === null) {
            return $empty;
        }
        $relative = $name === $origin ? '@' : substr($name, 0, -strlen('.'.$origin));
        $full = fn (string $rel) => $rel === '@' ? $origin : (str_ends_with($rel, '.') ? rtrim($rel, '.') : $rel.'.'.$origin);
        $records = $zone['records'];
        $soa = ['name' => $origin, 'type' => 'SOA', 'value' => sprintf('ns.%s. hostmaster.%s. %d 3600 900 1209600 300', $origin, $origin, $zone['serial'])];
        $out = ['origin' => $origin] + $empty;

        // A name at or below a child box belongs to the child. The answer is the delegation.
        $cut = null;
        foreach ($records as $r) {
            if ($r['group'] === 'child' && $r['type'] === 'NS' && ($relative === $r['name'] || str_ends_with($relative, '.'.$r['name']))
                && ($cut === null || strlen($r['name']) > strlen($cut))) {
                $cut = $r['name'];
            }
        }
        if ($cut !== null) {
            foreach ($records as $r) {
                if ($r['group'] !== 'child' || $r['type'] !== 'NS' || $r['name'] !== $cut) {
                    continue;
                }
                $out['authority'][] = ['name' => $full($cut), 'type' => 'NS', 'value' => $full($r['value'])];
                foreach ($records as $glue) {
                    if ($glue['name'] === $r['value'] && in_array($glue['type'], ['A', 'AAAA'], true)) {
                        $out['extra'][] = ['name' => $full($glue['name']), 'type' => $glue['type'], 'value' => $glue['value']];
                    }
                }
            }

            return ['code' => 'referral'] + $out;
        }

        $wanted = fn (array $r) => $type === 'ANY' || $r['type'] === $type;
        $at = array_values(array_filter($records, fn ($r) => $r['name'] === $relative));
        if ($relative === '@') {
            $at[] = ['name' => '@', 'type' => 'SOA', 'value' => $soa['value'], 'group' => 'self', 'about' => null];
        }
        if ($at === []) {
            // A name that is part of a longer record name exists and has no records of its own.
            if ($this->namesARecord($relative, $records)) {
                return ['code' => 'no_data', 'authority' => [$soa]] + $out;
            }
            // No record has this name. The most exact "every name below" record answers: the names
            // below a relayed box, then the places below this box that no other box holds.
            $star = null;
            foreach ($records as $r) {
                $covers = $r['name'] === '*' || (str_starts_with($r['name'], '*.') && str_ends_with($relative, substr($r['name'], 1)));
                if ($covers && ($star === null || strlen($r['name']) > strlen($star))) {
                    $star = $r['name'];
                }
            }
            $at = $star === null ? [] : array_values(array_filter($records, fn ($r) => $r['name'] === $star));
            if ($at === []) {
                return ['code' => 'no_name', 'authority' => [$soa]] + $out;
            }
        }
        foreach ($at as $r) {
            if (! $wanted($r)) {
                continue;
            }
            $out['answers'][] = ['name' => $name, 'type' => $r['type'], 'value' => $this->absolute($r['type'], $r['value'], $full)];
        }
        if ($out['answers'] === []) {
            return ['code' => 'no_data', 'authority' => [$soa]] + $out;
        }
        // The addresses of the names an answer points at, so the asker needs no second question.
        foreach ($out['answers'] as $a) {
            $target = match ($a['type']) {
                'NS' => $a['value'],
                'MX' => (string) (explode(' ', $a['value'])[1] ?? ''),
                'SRV' => (string) (explode(' ', $a['value'])[3] ?? ''),
                default => '',
            };
            $target = rtrim($target, '.');
            foreach ($records as $r) {
                if ($target !== '' && $full($r['name']) === $target && in_array($r['type'], ['A', 'AAAA'], true)) {
                    $extra = ['name' => $target, 'type' => $r['type'], 'value' => $r['value']];
                    if (! in_array($extra, $out['extra'], true)) {
                        $out['extra'][] = $extra;
                    }
                }
            }
        }

        return ['code' => 'answer'] + $out;
    }

    /**
     * Answers one DNS question in the wire form. Null when the packet is not a question this
     * server can read at all (too short, or an answer). $tcp lifts the size limit of UDP.
     */
    public function answer(string $packet, bool $tcp = false): ?string
    {
        if (strlen($packet) < 12) {
            return null;
        }
        $h = unpack('nid/nflags/nqd/nan/nns/nar', substr($packet, 0, 12));
        if (($h['flags'] & 0x8000) !== 0) {
            return null;
        }
        $opcode = ($h['flags'] >> 11) & 0xF;
        $rd = $h['flags'] & 0x0100;
        $head = fn (int $rcode, bool $aa, int $an = 0, int $ns = 0, int $ar = 0, bool $tc = false, int $qd = 1) => pack('nnnnnn', $h['id'], 0x8000 | ($opcode << 11) | ($aa ? 0x0400 : 0) | ($tc ? 0x0200 : 0) | $rd | $rcode, $qd, $an, $ns, $ar);

        if ($opcode !== 0) {
            return $head(self::RCODE_NOT_BUILT, false, qd: 0);
        }
        $pos = 12;
        $labels = $h['qd'] === 1 ? self::readName($packet, $pos) : null;
        if ($labels === null || strlen($packet) < $pos + 4) {
            return $head(self::RCODE_FORMAT, false, qd: 0);
        }
        $q = unpack('ntype/nclass', substr($packet, $pos, 4));
        $question = substr($packet, 12, $pos + 4 - 12);
        if ($q['class'] !== 1 && $q['class'] !== self::ANY) {
            return $head(self::RCODE_REFUSED, false).$question;
        }
        $type = $q['type'] === self::ANY ? 'ANY' : (array_search($q['type'], self::TYPES, true) ?: 'OTHER');
        $found = $this->lookup(implode('.', $labels), $type);

        $rcode = match ($found['code']) {
            'refused' => self::RCODE_REFUSED,
            'no_name' => self::RCODE_NO_NAME,
            default => self::RCODE_OK,
        };
        $aa = in_array($found['code'], ['answer', 'no_data', 'no_name'], true);
        $ttl = $this->zone()['ttl'];
        $sections = [];
        foreach (['answers', 'authority', 'extra'] as $section) {
            $sections[$section] = array_map(fn ($r) => self::record($r, $r['type'] === 'SOA' && $section === 'authority' ? min($ttl, 300) : $ttl), $found[$section]);
        }
        $body = implode('', $sections['answers']).implode('', $sections['authority']).implode('', $sections['extra']);
        $limit = $tcp ? 65535 : max(self::UDP_SIZE, self::askedSize($packet, $pos + 4, $h['ar']));
        if (12 + strlen($question) + strlen($body) > $limit) {
            // The answer does not fit. The asker is told to ask again over TCP.
            return $head($rcode, $aa, tc: true).$question;
        }

        return $head($rcode, $aa, count($sections['answers']), count($sections['authority']), count($sections['extra'])).$question.$body;
    }

    /** Makes a question packet for one name. For tests and for the check command. */
    public static function question(string $name, string $type = 'A', int $id = 1): string
    {
        return pack('nnnnnn', $id, 0, 1, 0, 0, 0).self::name($name).pack('nn', $type === 'ANY' ? self::ANY : (self::TYPES[strtoupper($type)] ?? 1), 1);
    }

    /**
     * Opens an answer packet as plain data. For tests and for the check command.
     *
     * @return array{id: int, rcode: int, authoritative: bool, truncated: bool, answers: list<array{name: string, type: string, value: string}>, authority: list<array{name: string, type: string, value: string}>, extra: list<array{name: string, type: string, value: string}>}|null
     */
    public static function open(string $packet): ?array
    {
        if (strlen($packet) < 12) {
            return null;
        }
        $h = unpack('nid/nflags/nqd/nan/nns/nar', substr($packet, 0, 12));
        $pos = 12;
        for ($i = 0; $i < $h['qd']; $i++) {
            if (self::readName($packet, $pos) === null) {
                return null;
            }
            $pos += 4;
        }
        $out = ['id' => $h['id'], 'rcode' => $h['flags'] & 0xF, 'authoritative' => ($h['flags'] & 0x0400) !== 0, 'truncated' => ($h['flags'] & 0x0200) !== 0,
            'answers' => [], 'authority' => [], 'extra' => []];
        foreach (['answers' => $h['an'], 'authority' => $h['ns'], 'extra' => $h['ar']] as $section => $count) {
            for ($i = 0; $i < $count; $i++) {
                $labels = self::readName($packet, $pos);
                if ($labels === null || strlen($packet) < $pos + 10) {
                    return null;
                }
                $r = unpack('ntype/nclass/Nttl/nlen', substr($packet, $pos, 10));
                $data = substr($packet, $pos + 10, $r['len']);
                $pos += 10 + $r['len'];
                $type = array_search($r['type'], self::TYPES, true) ?: (string) $r['type'];
                $out[$section][] = ['name' => implode('.', $labels), 'type' => $type, 'value' => self::readData($type, $data)];
            }
        }

        return $out;
    }

    // ── The wire form ────────────────────────────────────────────────────────────────────────

    /** Is the name, or a name below it, the name of a record? Then the name exists in the zone. */
    private function namesARecord(string $relative, array $records): bool
    {
        foreach ($records as $r) {
            if (! str_starts_with($r['name'], '*') && ($r['name'] === $relative || str_ends_with($r['name'], '.'.$relative))) {
                return true;
            }
        }

        return false;
    }

    /** The value of a record with every name in it written in full. */
    private function absolute(string $type, string $value, callable $full): string
    {
        $parts = explode(' ', $value);
        switch ($type) {
            case 'NS':
                return $full($value).'.';
            case 'MX':
                return $parts[0].' '.$full($parts[1] ?? '@').'.';
            case 'SRV':
                return $parts[0].' '.$parts[1].' '.$parts[2].' '.$full($parts[3] ?? '@').'.';
            case 'NAPTR':
                $last = array_pop($parts);

                return implode(' ', $parts).' '.$full((string) $last).'.';
            default:
                return $value;
        }
    }

    /** One record in the wire form. Names are written in full, with no compression. */
    private static function record(array $r, int $ttl): string
    {
        $v = $r['value'];
        $parts = explode(' ', $v);
        $data = match ($r['type']) {
            'A', 'AAAA' => (string) inet_pton($v),
            'NS' => self::name($v),
            'MX' => pack('n', (int) $parts[0]).self::name($parts[1] ?? ''),
            'SRV' => pack('nnn', (int) $parts[0], (int) ($parts[1] ?? 0), (int) ($parts[2] ?? 0)).self::name($parts[3] ?? ''),
            'TXT' => self::texts($v),
            'SOA' => self::name($parts[0]).self::name($parts[1]).pack('NNNNN', (int) $parts[2], (int) $parts[3], (int) $parts[4], (int) $parts[5], (int) $parts[6]),
            'NAPTR' => self::naptr($v),
            default => '',
        };

        return self::name($r['name']).pack('nnNn', self::TYPES[$r['type']], 1, $ttl, strlen($data)).$data;
    }

    /** A name as length-prefixed labels. */
    private static function name(string $name): string
    {
        $out = '';
        foreach (array_filter(explode('.', rtrim($name, '.')), fn ($l) => $l !== '') as $label) {
            $label = substr($label, 0, 63);
            $out .= chr(strlen($label)).$label;
        }

        return $out."\0";
    }

    /** The quoted texts of a TXT value, each as one length-prefixed text. */
    private static function texts(string $value): string
    {
        preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"/', $value, $m);
        $out = '';
        foreach ($m[1] === [] ? [$value] : $m[1] as $text) {
            foreach (str_split(stripslashes($text), 255) ?: [''] as $piece) {
                $out .= chr(strlen($piece)).$piece;
            }
        }

        return $out;
    }

    /** A NAPTR value: order, preference, three quoted texts and the replacement name. */
    private static function naptr(string $value): string
    {
        if (preg_match('/^(\d+) (\d+) "([^"]*)" "([^"]*)" "([^"]*)" (\S+)$/', $value, $m) !== 1) {
            return '';
        }

        return pack('nn', (int) $m[1], (int) $m[2]).chr(strlen($m[3])).$m[3].chr(strlen($m[4])).$m[4].chr(strlen($m[5])).$m[5].self::name($m[6]);
    }

    /**
     * Reads a name at $pos and moves $pos past it. Follows the short form (pointers) a question
     * may use. Null when the name is not well formed.
     *
     * @return list<string>|null
     */
    private static function readName(string $packet, int &$pos): ?array
    {
        $labels = [];
        $at = $pos;
        $jumped = false;
        for ($steps = 0; $steps < 128; $steps++) {
            if ($at >= strlen($packet)) {
                return null;
            }
            $len = ord($packet[$at]);
            if ($len === 0) {
                if (! $jumped) {
                    $pos = $at + 1;
                }

                return $labels;
            }
            if (($len & 0xC0) === 0xC0) {
                if ($at + 1 >= strlen($packet)) {
                    return null;
                }
                if (! $jumped) {
                    $pos = $at + 2;
                }
                $jumped = true;
                $at = (($len & 0x3F) << 8) | ord($packet[$at + 1]);

                continue;
            }
            if ($len > 63 || $at + 1 + $len > strlen($packet)) {
                return null;
            }
            $label = substr($packet, $at + 1, $len);
            if (preg_match('/^[A-Za-z0-9_*-]+$/', $label) !== 1) {
                return null;
            }
            $labels[] = strtolower($label);
            $at += 1 + $len;
        }

        return null;
    }

    /** The value of a record of an answer this class wrote, as text. */
    private static function readData(string $type, string $data): string
    {
        $pos = 0;
        $name = function () use ($data, &$pos) {
            return implode('.', self::readName($data, $pos) ?? []).'.';
        };
        switch ($type) {
            case 'A':
            case 'AAAA':
                return (string) inet_ntop($data);
            case 'NS':
                return $name();
            case 'MX':
                $pos = 2;

                return unpack('n', $data)[1].' '.$name();
            case 'SRV':
                $pos = 6;
                $n = unpack('n3', $data);

                return $n[1].' '.$n[2].' '.$n[3].' '.$name();
            case 'SOA':
                $a = $name();
                $b = $name();

                return $a.' '.$b.' '.implode(' ', unpack('N5', substr($data, $pos)));
            case 'TXT':
                $texts = [];
                while ($pos < strlen($data)) {
                    $len = ord($data[$pos]);
                    $texts[] = '"'.substr($data, $pos + 1, $len).'"';
                    $pos += 1 + $len;
                }

                return implode(' ', $texts);
            default:
                return bin2hex($data);
        }
    }

    /** The answer size the asker allows over UDP (the OPT record of the question), or 0. */
    private static function askedSize(string $packet, int $pos, int $extra): int
    {
        for ($i = 0; $i < $extra && $pos < strlen($packet); $i++) {
            if (self::readName($packet, $pos) === null || strlen($packet) < $pos + 10) {
                return 0;
            }
            $r = unpack('ntype/nclass/Nttl/nlen', substr($packet, $pos, 10));
            if ($r['type'] === 41) {
                return min(4096, $r['class']);
            }
            $pos += 10 + $r['len'];
        }

        return 0;
    }
}
