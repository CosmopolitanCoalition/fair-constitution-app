<?php

namespace App\Http\Controllers\Personal\Api;

use App\Support\ReaderLanguage;
use App\Http\Controllers\Controller;
use App\Services\Integrations\Integrations;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The receptionist for one person. A phone or chat agent, holding a key with the receptionist:use scope,
 * identifies a caller by number, offers real free slots, and books, moves or cancels that caller's own
 * appointments. Everything reads and writes the owner's calendar and contacts. A caller can never reach
 * an event that does not list their number.
 */
class ReceptionistApiController extends Controller
{
    public function __construct(private Integrations $integrations)
    {
    }

    /** Who is calling, what they may do, and what is already booked for them. */
    public function caller(Request $r)
    {
        $d = $r->validate(['phone' => 'required|string|max:40']);
        $uid = (string) $r->user()->id;
        $phone = CrmApiController::phone($d['phone']);
        $p = $this->profile($uid);
        $c = DB::table('crm_contacts')->where('user_id', $uid)->where('phone', $phone)->whereNull('deleted_at')->first();
        $class = $c->contact_class ?? 'unknown';
        $may = $p->enabled && $class !== 'blocked' && ($class !== 'unknown' || $p->allow_unknown);

        return [
            'phone' => $phone, 'known' => $c !== null, 'name' => $c->name ?? null, 'class' => $class, 'may_book' => $may,
            'greeting' => $p->greeting, 'types' => $this->types($uid),
            'appointments' => $may ? $this->mine($uid, $phone) : [],
        ];
    }

    public function appointmentTypes(Request $r)
    {
        return ['data' => $this->types((string) $r->user()->id)];
    }

    public function slots(Request $r)
    {
        $d = $r->validate(['type' => 'required|string|max:40', 'from' => 'required|date', 'to' => 'required|date|after:from']);
        $type = $this->type($r, $d['type']);

        return $this->freeSlots($r, $type, $d['from'], $d['to']);
    }

    public function appointments(Request $r)
    {
        $d = $r->validate(['phone' => 'required|string|max:40']);

        return ['data' => $this->mine((string) $r->user()->id, CrmApiController::phone($d['phone']))];
    }

    public function book(Request $r)
    {
        $d = $r->validate(['phone' => 'required|string|max:40', 'name' => 'nullable|string|max:160', 'type' => 'required|string|max:40', 'starts_at' => 'required|date']);
        $uid = (string) $r->user()->id;
        $phone = CrmApiController::phone($d['phone']);
        $p = $this->profile($uid);
        abort_unless($p->enabled, 409, __('The receptionist is switched off.'));
        $c = DB::table('crm_contacts')->where('user_id', $uid)->where('phone', $phone)->whereNull('deleted_at')->first();
        abort_if(($c->contact_class ?? '') === 'blocked', 403, __('This caller may not book.'));
        abort_if(! $c && ! $p->allow_unknown, 403, __('Only known contacts may book.'));
        $type = $this->type($r, $d['type']);
        $start = CarbonImmutable::parse($d['starts_at']);
        abort_if($start->lt(CarbonImmutable::now()->addHours($p->notice_hours)), 422, trans_choice('{1} That is too soon. At least :notice_hours hour of notice are needed.|[2,*] That is too soon. At least :notice_hours hours of notice are needed.', (int) $p->notice_hours, ['notice_hours' => $p->notice_hours]));
        $this->mustBeOffered($r, $type, $start);

        $name = $c->name ?? trim((string) ($d['name'] ?? '')) ?: $phone;
        if (! $c) {
            $cid = (string) Str::uuid();
            DB::table('crm_contacts')->insert(['id' => $cid, 'user_id' => $uid, 'name' => $name, 'phone' => $phone, 'contact_class' => 'standard',
                'tags' => json_encode(['receptionist']), 'created_at' => now(), 'updated_at' => now()]);
        } else {
            $cid = $c->id;
        }
        $cal = DB::table('personal_calendars')->where('user_id', $uid)->whereNull('household_id')->where('source', 'native')->first();
        if (! $cal) {
            $calId = (string) Str::uuid();
            DB::table('personal_calendars')->insert(['id' => $calId, 'user_id' => $uid, 'name' => 'Calendar', 'source' => 'native', 'created_at' => now(), 'updated_at' => now()]);
        }
        $id = (string) Str::uuid();
        DB::table('personal_events')->insert([
            'id' => $id, 'user_id' => $uid, 'calendar_id' => $cal->id ?? $calId, 'title' => __(':name with :name_2', ['name' => $type->name, 'name_2' => $name]),
            'starts_at' => $start->utc()->format('Y-m-d H:i:s'), 'ends_at' => $start->addMinutes($type->minutes)->utc()->format('Y-m-d H:i:s'),
            'status' => 'confirmed', 'notes' => 'receptionist:'.$type->slug, 'attendees' => json_encode([['name' => $name, 'phone' => $phone]]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('crm_notes')->insert(['id' => (string) Str::uuid(), 'user_id' => $uid, 'contact_id' => $cid, 'body' => __('Booked :name for :say.', ['name' => $type->name, 'say' => $this->say($r, $start)]),
            'channel' => 'call', 'created_at' => now(), 'updated_at' => now()]);
        $sent = $p->confirm_by_text && $this->text($uid, $phone, __('Booked: :name on :say. Reply to the number you called to change it.', ['name' => $type->name, 'say' => $this->say($r, $start)]));

        return response()->json(['id' => $id, 'when' => $start->toIso8601String(), 'type' => $type->name, 'text_sent' => $sent], 201);
    }

    public function change(Request $r, string $id)
    {
        $d = $r->validate(['phone' => 'required|string|max:40', 'starts_at' => 'required|date']);
        $uid = (string) $r->user()->id;
        $e = $this->callerEvent($uid, $id, CrmApiController::phone($d['phone']));
        $slug = Str::after((string) $e->notes, 'receptionist:');
        $type = $this->type($r, $slug);
        $start = CarbonImmutable::parse($d['starts_at']);
        abort_if($start->lt(CarbonImmutable::now()->addHours($this->profile($uid)->notice_hours)), 422, __('That is too soon.'));
        $this->mustBeOffered($r, $type, $start, $e->id);
        DB::table('personal_events')->where('id', $e->id)->update([
            'starts_at' => $start->utc()->format('Y-m-d H:i:s'), 'ends_at' => $start->addMinutes($type->minutes)->utc()->format('Y-m-d H:i:s'), 'updated_at' => now(),
        ]);

        return ['id' => $e->id, 'when' => $start->toIso8601String()];
    }

    public function cancel(Request $r, string $id)
    {
        $d = $r->validate(['phone' => 'required|string|max:40']);
        $e = $this->callerEvent((string) $r->user()->id, $id, CrmApiController::phone($d['phone']));
        DB::table('personal_events')->where('id', $e->id)->update(['status' => 'cancelled', 'updated_at' => now()]);

        return ['id' => $e->id, 'status' => 'cancelled'];
    }

    // --- the owner's own settings (a signed-in session, or a key with calendar:write)

    public function settings(Request $r)
    {
        $uid = (string) $r->user()->id;

        return ['profile' => $this->profile($uid), 'types' => DB::table('appointment_types')->where('user_id', $uid)->orderBy('name')->get()];
    }

    public function saveSettings(Request $r)
    {
        $d = $r->validate([
            'profile.enabled' => 'required|boolean', 'profile.greeting' => 'nullable|string|max:300', 'profile.allow_unknown' => 'required|boolean',
            'profile.confirm_by_text' => 'required|boolean', 'profile.notice_hours' => 'required|integer|between:0,720',
            'types' => 'present|array|max:30', 'types.*.slug' => ['required', 'string', 'max:40', 'regex:/^[a-z0-9-]+$/'], 'types.*.name' => 'required|string|max:120',
            'types.*.minutes' => 'required|integer|between:5,480', 'types.*.description' => 'nullable|string|max:300', 'types.*.active' => 'required|boolean',
        ]);
        abort_if(count(array_unique(array_column($d['types'], 'slug'))) !== count($d['types']), 422, __('Each type needs its own short name.'));
        $uid = (string) $r->user()->id;
        DB::transaction(function () use ($uid, $d) {
            DB::table('receptionist_profiles')->updateOrInsert(['user_id' => $uid], $d['profile'] + ['updated_at' => now(), 'created_at' => now()]);
            DB::table('appointment_types')->where('user_id', $uid)->delete();
            foreach ($d['types'] as $t) {
                DB::table('appointment_types')->insert($t + ['id' => (string) Str::uuid(), 'user_id' => $uid, 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        return $this->settings($r);
    }

    // --- helpers

    private function profile(string $uid): object
    {
        return DB::table('receptionist_profiles')->where('user_id', $uid)->first() ?? (object) [
            'user_id' => $uid, 'enabled' => false, 'greeting' => null, 'allow_unknown' => true, 'confirm_by_text' => true, 'notice_hours' => 2,
        ];
    }

    private function types(string $uid): array
    {
        return DB::table('appointment_types')->where('user_id', $uid)->where('active', true)->orderBy('name')->get(['slug', 'name', 'minutes', 'description'])->all();
    }

    private function type(Request $r, string $slug): object
    {
        $t = DB::table('appointment_types')->where('user_id', $r->user()->id)->where('slug', $slug)->where('active', true)->first();
        abort_unless($t, 404, __('There is no such appointment type.'));

        return $t;
    }

    private function freeSlots(Request $r, object $type, string $from, string $to): array
    {
        $inner = Request::create('/', 'GET', ['from' => $from, 'to' => $to, 'minutes' => $type->minutes, 'appointment_type' => $type->slug]);
        $inner->setUserResolver(fn () => $r->user());

        return app(CalendarApiController::class)->slots($inner);
    }

    /** A time may be booked only when it is one of the slots the owner's own rules offer. */
    private function mustBeOffered(Request $r, object $type, CarbonImmutable $start, ?string $ignoreEvent = null): void
    {
        if ($ignoreEvent) {
            DB::table('personal_events')->where('id', $ignoreEvent)->update(['status' => 'cancelled']);
        }
        try {
            $slots = $this->freeSlots($r, $type, $start->toIso8601String(), $start->addMinutes($type->minutes + 1)->toIso8601String())['data'];
        } finally {
            if ($ignoreEvent) {
                DB::table('personal_events')->where('id', $ignoreEvent)->update(['status' => 'confirmed']);
            }
        }
        $ok = collect($slots)->contains(fn ($s) => CarbonImmutable::parse($s['starts_at'])->equalTo($start));
        abort_unless($ok, 409, __('That time is not free.'));
    }

    private function mine(string $uid, string $phone): array
    {
        return DB::table('personal_events')->where('user_id', $uid)->whereNull('deleted_at')->where('status', '!=', 'cancelled')
            ->where('ends_at', '>=', now()->utc()->format('Y-m-d H:i:s'))->where('notes', 'like', 'receptionist:%')
            ->where('attendees', 'like', '%"phone":"'.$phone.'"%')->orderBy('starts_at')->get(['id', 'title', 'starts_at', 'ends_at'])->all();
    }

    private function callerEvent(string $uid, string $id, string $phone): object
    {
        $e = collect($this->mine($uid, $phone))->firstWhere('id', $id);
        abort_unless($e, 404, __('That appointment is not yours.'));

        return DB::table('personal_events')->find($id);
    }

    private function say(Request $r, CarbonImmutable $t): string
    {
        // Lane reader-language: whole sentence, with the day and month names of the language in use.
        $t = $t->setTimezone($r->user()->timezone ?: 'UTC');

        return __(':day at :time', ['day' => ReaderLanguage::date($t, 'l F j'), 'time' => ReaderLanguage::date($t, 'g:i A')]);
    }

    private function text(string $uid, string $to, string $body): bool
    {
        try {
            $cfg = $this->integrations->load($uid, 'texts');
            if (! $cfg) {
                return false;
            }
            $res = $this->integrations->client($uid, 'texts')->asForm()->post('/Messages.json', ['To' => $to, 'From' => $cfg['config']['from_number'] ?? '', 'Body' => $body]);

            return $res->successful();
        } catch (\Throwable) {
            return false;
        }
    }
}
