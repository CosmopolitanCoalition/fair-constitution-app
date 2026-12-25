<?php

namespace App\Services\Setup\Steps;

use App\Models\User;
use App\Services\Household\SharedDisplay;
use App\Services\Setup\Connect\ConnectStepPage;
use App\Support\BoxChoices;
use App\Support\ReaderLanguage;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

/**
 * Setup flow S5.2a (W-0781): a shared screen, who is using it. Person step.
 *
 * 'Set your display PIN' (each person sets their own; the password confirms it, as on the display
 * page). The household head also answers 'May screen guests use this screen?' Yes or No, kept per
 * household (BoxChoices::screenGuests); the display page refuses guest mode when the answer is No.
 * A household of one sees only the PIN field.
 */
class S5_2a extends ConnectStepPage
{
    public function component(): string
    {
        return self::STEP_PAGE;
    }

    public function part(): string
    {
        return 'screen';
    }

    public function props(Request $request, array $ctx): array
    {
        $uid = (string) $request->user()->id;
        $home = $this->household($uid);

        return $this->shape(
            (bool) rescue(fn () => app(SharedDisplay::class)->hasPin($uid), false, false),
            $home === null ? 1 : $home['size'],
            $home !== null && $home['role'] === 'head',
            $home === null ? true : BoxChoices::screenGuests($home['id']),
        );
    }

    public function sample(array $ctx): array
    {
        $head = in_array($ctx['role'] ?? null, ['owner', 'head'], true);

        return $this->shape(false, 3, $head, true);
    }

    public function rules(Request $request, array $ctx): array
    {
        return [
            'pin' => ['nullable', 'string', 'max:8'],
            'password' => ['nullable', 'required_with:pin', 'string'],
            'screen_guests' => ['nullable', 'boolean'],
        ];
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        $user = $request->user();
        $uid = (string) $user->id;
        $summary = [];
        $pin = trim((string) ($data['pin'] ?? ''));
        if ($pin !== '') {
            if (! Hash::check((string) $data['password'], (string) $user->password)) {
                throw new HttpResponseException(response()->json(['error' => __('The password is not correct.'), 'errors' => ['password' => [__('The password is not correct.')]]], 422));
            }
            $display = app(SharedDisplay::class);
            if (($problem = $display->pinProblem($pin)) !== null) {
                throw new HttpResponseException(response()->json(['error' => __($problem), 'errors' => ['pin' => [__($problem)]]], 422));
            }
            $display->setPin($uid, $pin);
            $summary[] = __('PIN set');
        }
        if (array_key_exists('screen_guests', $data) && $data['screen_guests'] !== null) {
            $home = $this->household($uid);
            if ($home === null || $home['role'] !== 'head') {
                throw new HttpResponseException(response()->json(['error' => __('Only the head of the household answers this.')], 403));
            }
            BoxChoices::setScreenGuests($home['id'], (bool) $data['screen_guests']);
            $summary[] = $data['screen_guests'] ? __('Screen guests yes') : __('Screen guests no');
        }

        return ['next' => null, 'summary' => $summary === [] ? null : ReaderLanguage::list($summary), 'reload' => false];
    }

    public function probe(?User $user): ?string
    {
        if ($user === null) {
            return null;
        }

        return (bool) rescue(fn () => Schema::hasTable('display_pins') && app(SharedDisplay::class)->hasPin((string) $user->id), false, false) ? 'done' : null;
    }

    /** @return array{id: string, role: string, size: int}|null the person's household, read only */
    private function household(string $uid): ?array
    {
        return rescue(function () use ($uid) {
            if (! Schema::hasTable('household_members')) {
                return null;
            }
            $m = DB::table('household_members')->where('user_id', $uid)->where('status', 'active')->orderBy('created_at')->first(['household_id', 'role']);
            if ($m === null) {
                return null;
            }
            $size = DB::table('household_members')->where('household_id', $m->household_id)->where('status', 'active')->count();

            return ['id' => (string) $m->household_id, 'role' => (string) $m->role, 'size' => (int) $size];
        }, null, false);
    }

    private function shape(bool $hasPin, int $size, bool $head, bool $guests): array
    {
        return [
            'part' => 'screen',
            'has_pin' => $hasPin,
            'household_size' => $size,
            // A household of one sees only the PIN field.
            'ask_guests' => $head && $size > 1,
            'screen_guests' => $guests,
        ];
    }
}
