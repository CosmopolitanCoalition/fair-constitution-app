<?php

namespace App\Services\Credentials;

use App\Support\CredentialVault;
use App\Support\SecretVault;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Keep one named secret in a person's own vault: store it, or replace the one of the same name. */
class PersonalSecrets
{
    /** @return string the credential id */
    public static function keep(string $uid, string $name, string $provider, string $value): string
    {
        $existing = DB::table('user_secrets')->where(['user_id' => $uid, 'owner_type' => 'user', 'owner_id' => $uid, 'name' => $name])->first();
        $id = $existing->id ?? (string) Str::uuid();
        $sealed = CredentialVault::seal('user', $uid, (string) $id, $value) + ['provider' => $provider, 'hint' => SecretVault::hint($value), 'updated_at' => now()];
        if ($existing) {
            DB::table('user_secrets')->where('id', $id)->update($sealed);
        } else {
            abort_if(DB::table('user_secrets')->where('user_id', $uid)->count() >= 100, 422, __('Too many stored secrets.'));
            DB::table('user_secrets')->insert($sealed + ['id' => $id, 'user_id' => $uid, 'name' => $name, 'owner_type' => 'user', 'owner_id' => $uid, 'created_at' => now()]);
        }

        return (string) $id;
    }
}
