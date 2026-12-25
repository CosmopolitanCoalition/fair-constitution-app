<?php

namespace App\Services\Sites\Toolkit;

use App\Services\Sites\ToolkitFulfilment;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * W-1050: TrepStar makes and posts discs and USB sticks. This class makes the two calls of its
 * public "HTTP Gateway API" (https://www.trepstar.com/http-gateway-api.asp, read 2026-12-24):
 *
 *   SubmitProductOrder        one order for one address
 *   getOrderStatusByInvoice   the state of up to 100 orders, by the order numbers this box gave
 *
 * The key goes in the body of a POST, never in an address. The refusal for a wrong key repeats the
 * key, so no answer text of the service is kept, shown or logged: the code of the answer picks one of
 * the sentences below. An answer that is not clearly a yes or a no is "unsure": the order may exist,
 * so nothing is ordered again until the state call has settled it.
 *
 * The public document names discs (CD, DVD) and USB sticks. It names no book.
 */
class TrepStar implements ToolkitFulfilment
{
    public const PROVIDER = 'trepstar';

    public const ORDER_URL = 'https://www.trepstar.com/custdata.asp';

    public const STATUS_URL = 'https://www.trepstar.com/custdataXML.asp';

    public const MAIL = ['standard', 'rtrackstandard', 'priority'];

    /** The most pieces in one order, and the most order numbers in one state call. */
    public const MAX_PIECES = 250;

    public const MAX_REFS = 100;

    /** The longest text the service takes in each field. */
    public const LIMITS = ['name' => 75, 'company' => 50, 'address' => 100, 'city' => 50, 'region' => 25, 'postcode' => 20, 'email' => 75];

    /**
     * What the public document does not settle, in one place. Nobody has made a call with a real key
     * yet. The first test order of the owner proves or corrects each line.
     *
     *   country_name: The document prefers the two-letter code. A place with no code is sent by its name.
     *   empty_email: An example of the document sends an empty email. This box leaves the field empty when the person gets no mail.
     *   status_root: The name of the outer XML element. The reader takes each StatusN section wherever it is.
     *   tracking: TrackingID is read as a plain code. Its form is not described.
     *   test_status: A test order is read as state ERROR with the number 20.
     *   key_check: The key test asks for an order number that does not exist. The answer 300 counts as a right key.
     */
    public const UNVERIFIED = ['country_name', 'empty_email', 'status_root', 'tracking', 'test_status', 'key_check'];

    /**
     * @param  list<array{id: string, quantity: int}>  $products
     */
    public function __construct(private readonly string $key, private readonly array $products = [], private readonly string $mail = 'standard', private readonly bool $notify = false) {}

    public function name(): string
    {
        return 'TrepStar';
    }

    /**
     * One order. $request also carries: ref (the order number), parcel (name, company, address, city,
     * region, postcode, country, email) and mode ("test" or "prod"). Every mode but "prod" is a test.
     *
     * @return array{ok: bool, tracking: ?string, message: string, state: string}  state: placed | failed | unsure
     */
    public function send(array $request): array
    {
        $p = (array) ($request['parcel'] ?? []);
        $say = fn (string $state, string $message) => ['ok' => $state === 'placed', 'tracking' => null, 'message' => $message, 'state' => $state];
        if ($this->products === [] || $this->pieces() < 1 || $this->pieces() > self::MAX_PIECES) {
            return $say('failed', __('Set the product number of the toolkit first.'));
        }
        $cut = fn (string $k) => mb_substr(trim((string) ($p[$k] ?? '')), 0, self::LIMITS[$k]);
        $fields = [
            'API_KEY' => $this->key,
            'source' => 'cdfulfill',
            'ordermethod' => 'url',
            'mode' => ($request['mode'] ?? 'test') === 'prod' ? 'prod' : 'test',
            'productid' => implode('x', array_column($this->products, 'id')),
            'quantity' => implode('x', array_column($this->products, 'quantity')),
            'Invoice' => (string) $request['ref'],
            'typeMailMethod' => in_array($this->mail, self::MAIL, true) ? $this->mail : 'standard',
            // The person who asked gets mail from the service only when the owner switched it on.
            'email' => $this->notify ? $cut('email') : '',
            'bSendOrderNotificationEmail' => $this->notify && $cut('email') !== '' ? '1' : '0',
            'nprice' => '0', // a toolkit is free: no price is printed in the parcel
            'name' => $cut('name'), 'co' => $cut('company'), 'addr' => $cut('address'), 'city' => $cut('city'), 'st' => $cut('region'), 'zip' => $cut('postcode'),
            'country' => mb_substr(trim((string) ($p['country'] ?? '')), 0, 60),
        ];
        $answer = $this->post(self::ORDER_URL, $fields);
        if ($answer === null || ! $answer->successful()) {
            return $say('unsure', __('TrepStar gave no clear answer. The order may be there. This box asks for its state and orders nothing again before that.'));
        }
        $text = $answer->body();
        if (str_contains($text, '[FAILURE]') || str_contains($text, '[ERRORMSGBEGIN]')) {
            $code = preg_match('/ERRCODE#(\d{6})/', $text, $m) === 1 ? $m[1] : '';

            // The order number is new for each order. "Duplicate" means that this same order arrived before.
            return $code === '000035' ? $say('placed', __('TrepStar has this order already.')) : $say('failed', self::sentence($code));
        }
        if (! str_contains($text, '[SUCCESS]')) {
            return $say('unsure', __('TrepStar gave no clear answer. The order may be there. This box asks for its state and orders nothing again before that.'));
        }

        return $say('placed', $fields['mode'] === 'prod'
            ? __('TrepStar took the order. It makes the toolkit when your account there has enough money.')
            : __('TrepStar took the test order. Nothing is made and nothing is billed. You can see it in your TrepStar account under the recent orders.'));
    }

    /**
     * The state of orders by their order numbers.
     *
     * @param  list<string>  $refs
     * @return array{ok: bool, message: string, orders: array<string, array{state: string, note: string, tracking: string}>}
     */
    public function statuses(array $refs): array
    {
        $refs = array_slice(array_values($refs), 0, self::MAX_REFS);
        $no = fn (string $message) => ['ok' => false, 'message' => $message, 'orders' => []];
        if ($refs === []) {
            return ['ok' => true, 'message' => '', 'orders' => []];
        }
        $answer = $this->post(self::STATUS_URL, ['function' => 'getOrderStatusByInvoice', 'API_KEY' => $this->key, 'Invoice' => implode('[*|*]', $refs)]);
        if ($answer === null || ! $answer->successful()) {
            return $no(__('TrepStar did not answer.'));
        }
        $sections = self::sections($answer->body());
        if ($sections === []) {
            return $no(__('TrepStar sent an answer this box cannot read.'));
        }
        if (in_array('200', array_column($sections, 'ErrorNum'), true)) {
            return $no(__('TrepStar refused the key.'));
        }
        $out = [];
        foreach ($sections as $i => $s) {
            // The document says that section N is the order number N of the call. The number in the section decides when it is there.
            $ref = $s['Invoice'] !== '' ? $s['Invoice'] : ($refs[$i] ?? '');
            if (in_array($ref, $refs, true)) {
                $out[$ref] = self::state($s);
            }
        }

        return ['ok' => true, 'message' => __('TrepStar answered.'), 'orders' => $out];
    }

    /**
     * Is the key right? It asks for an order number that does not exist. Nothing is ordered.
     *
     * @return array{ok: bool, message: string}
     */
    public function check(): array
    {
        $r = $this->statuses(['key-check-'.bin2hex(random_bytes(8))]);

        if (! $r['ok']) {
            return ['ok' => false, 'message' => $r['message']];
        }

        // Only "I know the key and not this order" is a yes. Any other number is not.
        return in_array('missing', array_column($r['orders'], 'state'), true) ? ['ok' => true, 'message' => __('TrepStar takes the key. Nothing was ordered.')]
            : ['ok' => false, 'message' => __('TrepStar sent an answer this box cannot read.')];
    }

    private function pieces(): int
    {
        return (int) array_sum(array_column($this->products, 'quantity'));
    }

    /** Null when no answer came. The error text is not kept: it can hold the request. A redirect is not followed, so the key stays with the service. */
    private function post(string $url, array $fields): ?Response
    {
        try {
            return Http::asForm()->timeout(30)->connectTimeout(10)->withoutRedirecting()->post($url, $fields);
        } catch (\Throwable) {
            return null;
        }
    }

    private static function sentence(string $code): string
    {
        return match ($code) {
            '000661', '000553' => __('TrepStar refused the key.'),
            '000555' => __('That product number is not in the TrepStar account of this key.'),
            '000101', '000010' => __('Set the product number of the toolkit first.'),
            '003101' => trans_choice('{1} One order holds up to :n piece.|[2,*] One order holds up to :n pieces.', self::MAX_PIECES, ['n' => self::MAX_PIECES]),
            '000013' => __('The parcel address has no name.'),
            default => __('TrepStar refused the order (code :code).', ['code' => $code !== '' ? $code : '?']),
        };
    }

    /** @return array{state: string, note: string, tracking: string} */
    private static function state(array $s): array
    {
        $is = fn (string $state, string $note = '', string $tracking = '') => ['state' => $state, 'note' => $note, 'tracking' => $tracking];
        if ($s['ErrorNum'] === '300') {
            return $is('missing', __('TrepStar does not have this order.'));
        }
        if ($s['ErrorNum'] !== '0') {
            return $is('unclear'); // a trouble of the service tells nothing about the order
        }

        return match (strtoupper($s['OrderStatus'])) {
            'HOLD' => $is('hold', __('TrepStar waits for money in your account there. Then it makes the toolkit.')),
            'PROCESSING' => $is('making'),
            'SHIPPED' => $is('shipped', '', mb_substr(trim((string) preg_replace('/[^A-Za-z0-9 -]+/', '', $s['TrackingID'])), 0, 60)),
            'ERROR' => $s['OrderStatusErrNum'] === '20'
                ? $is('test', __('This is a test order. It is never made or sent.'))
                : $is('error', __('TrepStar has a problem with the address of this parcel. Open the order in your TrepStar account and correct it there.')),
            default => $is('unknown'),
        };
    }

    /**
     * The StatusN sections of the answer. Read with a plain search: no outside entity is ever loaded.
     *
     * @return array<int, array<string, string>>  the place of the section, from 0, => its values
     */
    private static function sections(string $xml): array
    {
        if (preg_match_all('#<Status(\d{1,3})>(.*?)</Status\1>#si', substr($xml, 0, 500000), $m, PREG_SET_ORDER) < 1) {
            return [];
        }
        $out = [];
        foreach ($m as $one) {
            $row = [];
            foreach (['ErrorNum', 'Invoice', 'OrderStatus', 'OrderStatusErrNum', 'TrackingID'] as $k) {
                $v = preg_match('#<'.$k.'>(.*?)</'.$k.'>#si', $one[2], $f) === 1 ? $f[1] : '';
                $v = preg_match('/^\s*<!\[CDATA\[(.*?)\]\]>\s*$/s', $v, $c) === 1 ? $c[1] : $v;
                $row[$k] = trim(html_entity_decode($v, ENT_QUOTES | ENT_XML1, 'UTF-8'));
            }
            $out[(int) $one[1] - 1] = $row;
        }
        ksort($out);

        return $out;
    }
}
