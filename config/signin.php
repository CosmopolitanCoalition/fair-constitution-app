<?php

/*
 * Lane sec-signin (W-0655): the limits on wrong secrets (App\Services\Auth\SecretTries).
 *
 * Every place a secret is tried counts wrong tries in up to four counts:
 *   pair     one account or code from one address. Slows a person who mistypes.
 *   subject  one account or code from every address together. Many addresses cannot try one account without limit.
 *   share    how many tries one address may add to the subject count in one subject window.
 *            One address alone stays below the subject limit, so it cannot lock a person out.
 *   address  every account and code from one address. One address cannot try many accounts without limit.
 *
 * Each hold ends by time. The operator ends a hold at once with: php artisan signin:release <kind> <account or code>.
 * Each number can be set in .env. A kind not listed uses the defaults.
 */

$n = fn (string $name, int $default): int => max(1, (int) env($name, $default));

return [
    'defaults' => [
        'pair' => ['tries' => $n('SIGNIN_PAIR_TRIES', 5), 'seconds' => $n('SIGNIN_PAIR_SECONDS', 60)],
        'subject' => ['tries' => $n('SIGNIN_SUBJECT_TRIES', 20), 'seconds' => $n('SIGNIN_SUBJECT_SECONDS', 900)],
        'share' => ['tries' => $n('SIGNIN_SHARE_TRIES', 5)],
        'address' => ['tries' => $n('SIGNIN_ADDRESS_TRIES', 50), 'seconds' => $n('SIGNIN_ADDRESS_SECONDS', 900)],
    ],

    'kinds' => [
        // An API key is 40 random letters. Guessing one is not possible, so the address count is wide:
        // a device that still sends a removed key does not hold the address of other devices.
        'api_key' => ['address' => ['tries' => $n('SIGNIN_API_KEY_ADDRESS_TRIES', 300), 'seconds' => 900]],
        // A routine hook address and an OIDC client secret are long secrets too.
        'hook_secret' => ['address' => ['tries' => $n('SIGNIN_HOOK_ADDRESS_TRIES', 100), 'seconds' => 900]],
        'oidc_client' => ['address' => ['tries' => $n('SIGNIN_OIDC_ADDRESS_TRIES', 30), 'seconds' => 900]],
    ],

    // Days a record of a wrong try is kept. Older records are removed in small steps.
    'keep_days' => $n('SIGNIN_KEEP_DAYS', 90),
];
