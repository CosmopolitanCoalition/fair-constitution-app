<?php

namespace App\Services\Dav;

use App\Http\Controllers\Personal\Api\CalendarApiController;
use App\Http\Controllers\Personal\Api\CrmApiController;
use App\Models\User;
use App\Services\Personal\ChangeFeed;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Lane dav-sync (W-0680): a phone app saves or removes one event or one contact card.
 *
 * A save goes through the same methods the app's own screens call: the calendar API makes and
 * changes an event, the contacts API makes and changes a card. So the same checks, the same row
 * shape and the same change-feed rows hold for a phone as for the app. The text the phone sent
 * is kept beside the item in dav_objects, so the fields the node has no column for come back to
 * the phone unchanged.
 *
 * A removal marks the item deleted, the way a pull from an outside account does, and writes the
 * change-feed row. The kept text row stays, so a sync report names the removed item by the file
 * name the phone knows.
 *
 * Each method returns ['status' => HTTP code, 'message' => plain sentence or null].
 */
final class DavWrites
{
    public function __construct(private readonly DavStore $store) {}

    /**
     * Saves one event. $existing is the live event under that name, or null for a new one.
     *
     * @param  array{fields: array<string, mixed>, uid: string, repeats: bool}  $read  what ICalendar::read() gave
     * @return array{status: int, message: ?string, row?: object, dav?: object}
     */
    public function putEvent(User $user, array $cal, ?object $existing, string $name, array $read, string $raw): array
    {
        $data = $read['fields'] + ['force' => true];
        // The times go to the API with their zone written out, so no server zone setting can move them.
        foreach (['starts_at', 'ends_at'] as $k) {
            $data[$k] = CarbonImmutable::parse((string) $data[$k], 'UTC')->utc()->format('Y-m-d\TH:i:s\Z');
        }

        return DB::transaction(function () use ($user, $cal, $existing, $name, $read, $raw, $data) {
            $api = app(CalendarApiController::class);
            if ($existing === null) {
                [$out, $problem] = $this->call($user, $data + ['calendar_id' => $cal['id']], fn (Request $r) => $api->book($r));
            } else {
                [$out, $problem] = $this->call($user, $data, fn (Request $r) => $api->change($r, (string) $existing->id));
            }
            if ($problem !== null) {
                return $problem;
            }
            $id = (string) ($out['data']['id'] ?? '');
            $row = DB::table('personal_events')->where('id', $id)->first();
            if ($row === null) {
                return ['status' => 500, 'message' => __('The event was not saved.')];
            }
            $dav = $this->keep($user, $cal, 'event', $row, $name, $read['uid'], (bool) $read['repeats'], $raw);

            return ['status' => $existing === null ? 201 : 204, 'message' => null, 'row' => $row, 'dav' => $dav];
        });
    }

    /**
     * Saves one contact card in the person's own address book.
     *
     * @param  array{fields: array<string, mixed>, uid: string}  $read  what VCard::read() gave
     * @return array{status: int, message: ?string, row?: object, dav?: object}
     */
    public function putContact(User $user, array $book, ?object $existing, string $name, array $read, string $raw): array
    {
        $f = $read['fields'];
        $data = ['name' => $f['name'], 'organization' => $f['organization'], 'email' => $f['email'], 'phone' => $f['phone'], 'tags' => $f['tags']];

        return DB::transaction(function () use ($user, $book, $existing, $name, $read, $raw, $data) {
            $api = app(CrmApiController::class);
            if ($existing === null) {
                [$out, $problem] = $this->call($user, $data, fn (Request $r) => $api->store($r));
            } else {
                [$out, $problem] = $this->call($user, $data, fn (Request $r) => $api->update($r, (string) $existing->id));
            }
            if ($problem !== null) {
                return $problem;
            }
            $id = (string) ($out['data']['id'] ?? '');
            $row = DB::table('crm_contacts')->where('id', $id)->first();
            if ($row === null) {
                return ['status' => 500, 'message' => __('The card was not saved.')];
            }
            $dav = $this->keep($user, $book, 'contact', $row, $name, $read['uid'], false, $raw);

            return ['status' => $existing === null ? 201 : 204, 'message' => null, 'row' => $row, 'dav' => $dav];
        });
    }

    /** Removes one event or one card. The caller has checked that the person may write to the collection. */
    public function remove(User $user, array $coll, object $row): array
    {
        $table = $coll['kind'] === 'event' ? 'personal_events' : 'crm_contacts';
        DB::table($table)->where('id', $row->id)->whereNull('deleted_at')->update(['deleted_at' => now(), 'updated_at' => now()]);
        // The same change-feed row the app writes, so the person's other screens load the list again.
        app(ChangeFeed::class)->recordFor([(string) $user->getKey(), $row->user_id ?? null], $coll['kind'], (string) $row->id, 'removed');

        return ['status' => 204, 'message' => null];
    }

    /**
     * Calls one method of the app's API as the person, with a request made here. Returns the
     * answer as an array, or a problem in the shape this class returns.
     *
     * @return array{0: array<string, mixed>, 1: ?array{status: int, message: ?string}}
     */
    private function call(User $user, array $data, callable $method): array
    {
        $request = Request::create('/dav', 'POST', $data);
        $request->setUserResolver(fn () => $user);
        try {
            $answer = $method($request);
        } catch (ValidationException $e) {
            return [[], ['status' => 400, 'message' => (string) collect($e->errors())->flatten()->first()]];
        } catch (HttpExceptionInterface $e) {
            return [[], ['status' => $e->getStatusCode() === 404 ? 404 : ($e->getStatusCode() >= 500 ? 500 : 409), 'message' => $e->getMessage() ?: null]];
        }
        if ($answer instanceof JsonResponse) {
            $answer = $answer->getData(true);
        }

        return [json_decode(json_encode($answer) ?: '[]', true) ?: [], null];
    }

    /** Keeps the text the app sent beside the item, under the name the app chose. */
    private function keep(User $user, array $coll, string $kind, object $row, string $name, string $uid, bool $repeats, string $raw): object
    {
        $now = now();
        $values = ['kind' => $kind, 'item_id' => (string) $row->id, 'user_id' => (string) $user->getKey(), 'uid' => $uid, 'repeats' => $repeats,
            'raw' => $raw, 'item_stamp' => $this->store->stamp($coll, $row), 'updated_at' => $now];
        // One kept text for each item in a collection. An older one under another name goes.
        DB::table('dav_objects')->where('collection_id', $coll['collection_id'])->where('kind', $kind)
            ->where('item_id', (string) $row->id)->where('name', '!=', $name)->delete();
        $found = DB::table('dav_objects')->where('collection_id', $coll['collection_id'])->where('name', $name)->first();
        if ($found !== null) {
            DB::table('dav_objects')->where('id', $found->id)->update($values);
            $id = (string) $found->id;
        } else {
            $id = (string) Str::uuid();
            DB::table('dav_objects')->insert($values + ['id' => $id, 'collection_id' => $coll['collection_id'], 'name' => $name, 'created_at' => $now]);
        }

        return DB::table('dav_objects')->where('id', $id)->first();
    }
}
