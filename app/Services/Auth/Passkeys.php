<?php

namespace App\Services\Auth;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Passkeys (WebAuthn), checked here without an outside library.
 *
 * Registration stores the public key the device made. Sign-in checks a signature the device makes
 * over a fresh challenge. Each check confirms the challenge, the site address, the site id hash and
 * that a person was present. ES256 and RS256 keys are accepted. Attestation is "none": the node does
 * not ask which brand of device made the key. The private key never leaves the person's device.
 */
class Passkeys
{
    public function count(string $userId): int
    {
        return DB::table('user_passkeys')->where('user_id', $userId)->count();
    }

    /** Options for navigator.credentials.create(). The challenge is kept in the session. */
    public function registrationOptions(Request $request, object $user): array
    {
        $challenge = $this->challenge($request, 'passkey.register');

        return [
            'challenge' => $challenge,
            'rp' => ['id' => $request->getHost(), 'name' => (string) config('app.name', 'Statecraft')],
            'user' => ['id' => OidcClient::b64url((string) $user->id), 'name' => (string) $user->email, 'displayName' => (string) ($user->display_name ?? $user->name)],
            'pubKeyCredParams' => [['type' => 'public-key', 'alg' => -7], ['type' => 'public-key', 'alg' => -257]],
            'authenticatorSelection' => ['residentKey' => 'preferred', 'userVerification' => 'preferred'],
            'attestation' => 'none',
            'timeout' => 120000,
            'excludeCredentials' => DB::table('user_passkeys')->where('user_id', $user->id)->pluck('credential_id')
                ->map(fn ($id) => ['type' => 'public-key', 'id' => $id])->values()->all(),
        ];
    }

    /** Store a new passkey from the browser's answer. Returns false when any check fails. */
    public function register(Request $request, string $userId, string $name, string $clientDataJson, string $attestationObject): bool
    {
        $challenge = $request->session()->pull('passkey.register');
        if (! $this->clientDataOk($request, $clientDataJson, 'webauthn.create', $challenge)) {
            return false;
        }
        try {
            $att = self::cbor(OidcClient::unb64url($attestationObject))[0];
        } catch (\Throwable) {
            return false;
        }
        $auth = is_array($att) ? ($att['authData'] ?? null) : null;
        if (! is_string($auth) || strlen($auth) < 55 || ! $this->authDataOk($request, $auth) || ! (ord($auth[32]) & 0x40)) {
            return false; // bit 0x40: the data carries a new credential
        }
        $idLen = unpack('n', substr($auth, 53, 2))[1];
        $credentialId = substr($auth, 55, $idLen);
        try {
            $cose = self::cbor(substr($auth, 55 + $idLen))[0];
        } catch (\Throwable) {
            return false;
        }
        $pem = is_array($cose) ? self::cosePem($cose) : null;
        if ($pem === null || $idLen < 1 || $idLen > 1023 || strlen($credentialId) !== $idLen) {
            return false;
        }
        $id = OidcClient::b64url($credentialId);
        if (DB::table('user_passkeys')->where('credential_id', $id)->exists() || $this->count($userId) >= 20) {
            return false;
        }
        DB::table('user_passkeys')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $userId, 'credential_id' => $id, 'public_key_pem' => $pem,
            'name' => mb_substr(trim($name) ?: __('Passkey'), 0, 80), 'sign_count' => unpack('N', substr($auth, 33, 4))[1],
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return true;
    }

    /** Options for navigator.credentials.get(). With a person named, only their passkeys are offered. */
    /** $verify: work row W-1080, the device must check the person (user verification required). */
    public function assertionOptions(Request $request, ?string $userId = null, bool $verify = false): array
    {
        return [
            'challenge' => $this->challenge($request, 'passkey.assert'),
            'rpId' => $request->getHost(),
            'userVerification' => $verify ? 'required' : 'preferred',
            'timeout' => 120000,
            'allowCredentials' => $userId === null ? [] : DB::table('user_passkeys')->where('user_id', $userId)->pluck('credential_id')
                ->map(fn ($id) => ['type' => 'public-key', 'id' => $id])->values()->all(),
        ];
    }

    /** The id of the person a signed answer proves, or null. */
    public function assert(Request $request, string $credentialId, string $clientDataJson, string $authenticatorData, string $signature): ?string
    {
        $challenge = $request->session()->pull('passkey.assert');
        $row = DB::table('user_passkeys')->where('credential_id', $credentialId)->first();
        $auth = OidcClient::unb64url($authenticatorData);
        if (! $row || ! $this->clientDataOk($request, $clientDataJson, 'webauthn.get', $challenge) || strlen($auth) < 37 || ! $this->authDataOk($request, $auth)) {
            return null;
        }
        $signed = $auth.hash('sha256', OidcClient::unb64url($clientDataJson), true);
        if (@openssl_verify($signed, OidcClient::unb64url($signature), (string) $row->public_key_pem, OPENSSL_ALGO_SHA256) !== 1) {
            return null;
        }
        // A counter that goes backwards means the key was copied. Devices that do not count send zero.
        $count = unpack('N', substr($auth, 33, 4))[1];
        if (($count !== 0 || (int) $row->sign_count !== 0) && $count <= (int) $row->sign_count) {
            return null;
        }
        DB::table('user_passkeys')->where('id', $row->id)->update(['sign_count' => $count, 'last_used_at' => now(), 'updated_at' => now()]);

        return (string) $row->user_id;
    }

    private function challenge(Request $request, string $key): string
    {
        $challenge = OidcClient::b64url(random_bytes(32));
        $request->session()->put($key, ['value' => $challenge, 'at' => time()]);

        return $challenge;
    }

    private function clientDataOk(Request $request, string $clientDataJson, string $type, mixed $challenge): bool
    {
        $data = json_decode(OidcClient::unb64url($clientDataJson), true);

        return is_array($data) && is_array($challenge) && time() - (int) ($challenge['at'] ?? 0) <= 300
            && ($data['type'] ?? null) === $type
            && is_string($data['challenge'] ?? null) && hash_equals((string) $challenge['value'], $data['challenge'])
            && is_string($data['origin'] ?? null) && hash_equals($request->getSchemeAndHttpHost(), $data['origin']);
    }

    /**
     * Work row W-1080: true when the device checked the person for this answer: the "user
     * verified" bit (0x04) of the flags byte of the authenticator data is set. A fingerprint, a
     * face or the PIN of the device sets it. $authenticatorData is the base64url text the browser sent.
     */
    public static function userVerified(string $authenticatorData): bool
    {
        $auth = OidcClient::unb64url($authenticatorData);

        return strlen($auth) >= 37 && (ord($auth[32]) & 0x04) === 0x04;
    }

    /** The site id hash matches this host and the "person present" bit is set. */
    private function authDataOk(Request $request, string $auth): bool
    {
        return hash_equals(hash('sha256', $request->getHost(), true), substr($auth, 0, 32)) && (ord($auth[32]) & 0x01) === 0x01;
    }

    /** A COSE public key as PEM. EC P-256 (ES256) and RSA (RS256) only. */
    private static function cosePem(array $cose): ?string
    {
        $kty = $cose[1] ?? null;
        if ($kty === 2 && ($cose[3] ?? null) === -7 && ($cose[-1] ?? null) === 1
            && is_string($cose[-2] ?? null) && is_string($cose[-3] ?? null) && strlen($cose[-2]) === 32 && strlen($cose[-3]) === 32) {
            $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200')."\x04".$cose[-2].$cose[-3];

            return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
        }
        if ($kty === 3 && ($cose[3] ?? null) === -257 && is_string($cose[-1] ?? null) && is_string($cose[-2] ?? null) && strlen($cose[-1]) >= 256) {
            return OidcClient::rsaPem($cose[-1], $cose[-2]);
        }

        return null;
    }

    /**
     * A small CBOR reader: integers, byte and text strings, arrays, maps, and the simple values.
     * It covers what a passkey sends. Anything else throws.
     *
     * @return array{0: mixed, 1: int} the value and the bytes read
     */
    public static function cbor(string $data, int $at = 0, int $depth = 0): array
    {
        if ($depth > 8 || $at >= strlen($data)) {
            throw new \RuntimeException('cbor');
        }
        $first = ord($data[$at]);
        $major = $first >> 5;
        $info = $first & 0x1F;
        $pos = $at + 1;
        if ($major === 7) {
            return match ($info) {
                20 => [false, 1], 21 => [true, 1], 22 => [null, 1],
                default => throw new \RuntimeException('cbor'),
            };
        }
        if ($info < 24) {
            $n = $info;
        } elseif ($info <= 27) {
            $size = 1 << ($info - 24);
            if ($pos + $size > strlen($data)) {
                throw new \RuntimeException('cbor');
            }
            $n = 0;
            foreach (str_split(substr($data, $pos, $size)) as $byte) {
                $n = ($n << 8) | ord($byte);
            }
            $pos += $size;
        } else {
            throw new \RuntimeException('cbor');
        }
        switch ($major) {
            case 0: return [$n, $pos - $at];
            case 1: return [-1 - $n, $pos - $at];
            case 2:
            case 3:
                if ($n > strlen($data) - $pos) {
                    throw new \RuntimeException('cbor');
                }

                return [substr($data, $pos, $n), $pos - $at + $n];
            case 4:
            case 5:
                if ($n > 64) {
                    throw new \RuntimeException('cbor');
                }
                $out = [];
                for ($i = 0; $i < $n; $i++) {
                    if ($major === 5) {
                        [$key, $used] = self::cbor($data, $pos, $depth + 1);
                        $pos += $used;
                        if (! is_int($key) && ! is_string($key)) {
                            throw new \RuntimeException('cbor');
                        }
                    }
                    [$value, $used] = self::cbor($data, $pos, $depth + 1);
                    $pos += $used;
                    $major === 5 ? $out[$key] = $value : $out[] = $value;
                }

                return [$out, $pos - $at];
        }
        throw new \RuntimeException('cbor');
    }
}
