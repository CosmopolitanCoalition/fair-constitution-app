<?php

namespace App\Services\Sites\Blocks;

use App\Services\Organizations\Books\OpenBooks;
use App\Services\Payments\Money;
use App\Services\Payments\PaymentButtons;
use App\Services\Payments\PaymentReports;
use App\Services\Sites\SiteContext;
use App\Services\Sites\SiteRefused;
use App\Support\ReaderLanguage;
use Illuminate\Support\Carbon;

/**
 * W-1046: the donation block. It shows one donation button of the owner of the site: the amounts
 * offered and an amount the giver chooses, a goal with a bar, and a chart of the gifts by month.
 *
 * The figures are the payment reports of the owner, read at each visit. Each gift is one payment
 * report. The page names no giver. The bar and the chart are drawn on the server, because a public
 * page runs no script of the app.
 */
class DonateBlock extends BaseBlock
{
    /** The most a goal may be, in whole units of the currency (the form takes 7 digits). */
    private const WRONG_GOAL = 'Write the goal as a number, for example 5000.';

    public function kind(): string
    {
        return 'donate';
    }

    public function clean(array $input, SiteContext $ctx): array
    {
        $button = is_string($input['button'] ?? null) ? strtolower($input['button']) : '';
        $card = app(PaymentButtons::class)->giftOf($ctx->ownerType, $ctx->ownerId, $button);
        if ($card === null) {
            throw new SiteRefused(__('Choose a donation button of the owner of this site. Make one on the Payments page.'));
        }
        $goal = $this->line($input, 'goal', 12);
        if ($goal !== '' && (int) Money::parse($goal, $card['currency']) <= 0) {
            throw new SiteRefused(__(self::WRONG_GOAL));
        }
        $from = $this->day($input, 'from');
        $until = $this->day($input, 'until');
        if ($from !== '' && $until !== '' && $until < $from) {
            throw new SiteRefused(__('The last day is not before the first day.'));
        }

        return ['title' => $this->line($input, 'title', 120), 'text' => $this->line($input, 'text', 300), 'button' => $button,
            'goal' => $goal, 'from' => $from, 'until' => $until, 'chart' => (bool) ($input['chart'] ?? true)];
    }

    public function present(array $data, SiteContext $ctx): ?array
    {
        $card = app(PaymentButtons::class)->giftOf($ctx->ownerType, $ctx->ownerId, (string) ($data['button'] ?? ''));
        if ($card === null) {
            return null;
        }
        $from = (string) ($data['from'] ?? '') !== '' ? Carbon::parse((string) $data['from'], 'UTC') : null;
        // The last day counts whole.
        $end = (string) ($data['until'] ?? '') !== '' ? Carbon::parse((string) $data['until'], 'UTC')->addDay() : null;
        $sum = app(PaymentReports::class)->gifts($ctx->ownerType, $ctx->ownerId, $card['id'], $card['currency'], $from, $end);
        $goal = (int) Money::parse((string) ($data['goal'] ?? ''), $card['currency']);
        $url = $ctx->nodeUrl((string) $card['pay_url']);
        $books = app(OpenBooks::class)->beside($ctx->ownerType, $ctx->ownerId);
        $most = max([1, ...array_column($sum['months'], 'minor')]);

        return [
            'title' => (string) ($data['title'] ?? ''), 'text' => (string) ($data['text'] ?? ''), 'interval' => $card['interval'], 'url' => $url,
            'amounts' => array_map(fn (string $a) => ['label' => $a.' '.$card['currency'], 'url' => $url.'?amount='.$a], $card['suggested']),
            'open' => $end === null || $end->isFuture(), 'until' => $end?->copy()->subDay()->toDateString(),
            'raised' => Money::show($sum['raised'], $card['currency']), 'gifts' => $sum['gifts'],
            'goal' => $goal > 0 ? Money::show($goal, $card['currency']) : null,
            'percent' => $goal > 0 ? intdiv($sum['raised'] * 100, $goal) : null,
            // W-1120: what the organization pays, beside the request for a gift, while its accounts are open.
            'books' => $books === null ? null : ['href' => $ctx->nodeUrl($books['href']), 'paid' => ReaderLanguage::list($books['paid'])],
            'months' => ($data['chart'] ?? true) ? array_map(fn (array $m) => [
                'name' => Carbon::parse($m['month'].'-01', 'UTC')->locale(app()->getLocale())->isoFormat('MMMM YYYY'),
                'amount' => Money::show($m['minor'], $card['currency']), 'width' => intdiv($m['minor'] * 100, $most),
            ], $sum['months']) : [],
        ];
    }

    /** A day as YYYY-MM-DD, or empty. */
    private function day(array $input, string $key): string
    {
        $value = is_string($input[$key] ?? null) ? trim($input[$key]) : '';
        if ($value === '') {
            return '';
        }
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new SiteRefused(__('Write a day as year, month and day.'));
        }

        return $value;
    }
}
