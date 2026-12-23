<?php

namespace App\Services\Outside;

use App\Services\Texts\TextProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The text message door of the spoken commands, served by a person's telephone channel.
 * A dictated text is held on its outside thread as "pending". It is sent only when the person
 * presses Send on the page. A person with no telephone channel is not ready, so the spoken
 * command says that texts are not set up.
 */
class OutsideTextProvider implements TextProvider
{
    public function ready(string $userId): bool
    {
        return Schema::hasTable('outside_channels')
            && DB::table('outside_channels')->where('user_id', $userId)->where('kind', 'telephone')->where('enabled', true)->exists();
    }

    public function hold(string $userId, string $toNumber, string $toName, string $body): string
    {
        $address = OutsideThreads::normalize('telephone', $toNumber);
        if ($address === null) {
            return __('That number is not one I can text.');
        }
        $threads = app(OutsideThreads::class);
        $held = $threads->reply($userId, (string) $threads->open($userId, 'telephone', $address, $toName)->id, $body);

        return is_string($held) ? $held : __('Your text to :to_name is held. Open People outside the mesh and press Send.', ['to_name' => $toName]);
    }
}
