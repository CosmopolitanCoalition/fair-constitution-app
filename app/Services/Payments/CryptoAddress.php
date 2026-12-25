<?php

namespace App\Services\Payments;

/**
 * Work row W-1117: the public address of a wallet, as display text (PaymentHandles, kind "crypto").
 *
 * The box shows the address and never uses it. Coins sent to a wrong address are lost, so an address with a
 * check value (Bitcoin, Litecoin, Dogecoin) must pass that check. The addresses of Ethereum, Monero and
 * Solana are checked by their form only. The secret of a wallet is known and refused.
 */
final class CryptoAddress
{
    private const BASE58 = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';

    private const BECH32 = 'qpzry9x8gf2tvdw0s3jn54khce6mua7l';

    /** The first byte of an address with a check value. */
    private const VERSIONS = [0x00 => 'bitcoin', 0x05 => 'bitcoin', 0x30 => 'litecoin', 0x32 => 'litecoin', 0x1E => 'dogecoin', 0x16 => 'dogecoin'];

    /** The coin and the address, or null when the text is no complete address. A payment link of a wallet ("bitcoin:...") is read too. */
    public static function read(string $typed): ?array
    {
        $v = (string) preg_replace('/\?.*$/s', '', (string) preg_replace('/^(?:bitcoin|litecoin|dogecoin|ethereum|monero|solana):/i', '', trim($typed)));
        $coin = match (true) {
            preg_match('/^(bc|ltc)1/i', $v) === 1 => self::segwit($v),
            preg_match('/^0x[0-9a-fA-F]{40}$/D', $v) === 1 => 'ethereum',
            preg_match('/^[48][1-9A-HJ-NP-Za-km-z]{94}(?:[1-9A-HJ-NP-Za-km-z]{11})?$/D', $v) === 1 => 'monero',
            default => self::base58Coin($v),
        };

        return $coin === null ? null : ['coin' => ucfirst($coin), 'address' => preg_match('/^(bc|ltc)1/i', $v) === 1 ? strtolower($v) : $v];
    }

    /** Is this the secret key of a wallet, and not its address? */
    public static function isSecret(string $typed): bool
    {
        $v = trim($typed);
        $raw = strlen($v) >= 50 && strlen($v) <= 90 ? self::decode($v) : null;

        return preg_match('/^(?:0x)?[0-9a-fA-F]{64}$/D', $v) === 1
            // 64 bytes: the key pair of Solana. 37 or 38 bytes with a good check value: a secret key to import in a wallet.
            || ($raw !== null && (strlen($raw) === 64 || (in_array(strlen($raw), [37, 38], true) && self::checked($raw))));
    }

    private static function base58Coin(string $v): ?string
    {
        $raw = strlen($v) >= 25 && strlen($v) <= 44 ? self::decode($v) : null;

        return match (true) {
            $raw === null => null,
            strlen($raw) === 25 && self::checked($raw) => self::VERSIONS[ord($raw[0])] ?? null,
            strlen($raw) === 32 => 'solana',
            default => null,
        };
    }

    private static function checked(string $raw): bool
    {
        return substr(hash('sha256', hash('sha256', substr($raw, 0, -4), true), true), 0, 4) === substr($raw, -4);
    }

    /** The bytes of a base58 text, or null when it holds another sign. */
    private static function decode(string $v): ?string
    {
        $bytes = [];
        foreach (str_split($v) as $c) {
            $carry = strpos(self::BASE58, $c);
            if ($carry === false) {
                return null;
            }
            foreach ($bytes as $i => $b) {
                $carry += $b * 58;
                $bytes[$i] = $carry & 0xFF;
                $carry >>= 8;
            }
            while ($carry > 0) {
                $bytes[] = $carry & 0xFF;
                $carry >>= 8;
            }
        }

        return str_repeat("\0", strspn($v, '1')).implode('', array_map('chr', array_reverse($bytes)));
    }

    /** An address that starts with bc1 or ltc1 (BIP 173 and BIP 350). */
    private static function segwit(string $v): ?string
    {
        $low = strtolower($v);
        if (($v !== $low && $v !== strtoupper($v)) || strlen($v) > 90) {
            return null;
        }
        $at = strpos($low, '1');
        $name = substr($low, 0, (int) $at);
        $data = [];
        foreach (str_split(substr($low, $at + 1)) as $c) {
            $n = strpos(self::BECH32, $c);
            if ($n === false) {
                return null;
            }
            $data[] = $n;
        }
        if (count($data) < 10) {
            return null; // only a part of an address
        }
        $sum = 1;
        $letters = array_map('ord', str_split($name));
        foreach ([...array_map(fn ($o) => $o >> 5, $letters), 0, ...array_map(fn ($o) => $o & 31, $letters), ...$data] as $n) {
            $top = $sum >> 25;
            $sum = (($sum & 0x1FFFFFF) << 5) ^ $n;
            foreach ([0x3B6A57B2, 0x26508E6D, 0x1EA119FA, 0x3D4233DD, 0x2A1462B3] as $i => $g) {
                $sum ^= ($top >> $i) & 1 ? $g : 0;
            }
        }
        $size = intdiv((count($data) - 7) * 5, 8);
        $good = $data[0] === 0 ? $sum === 1 && in_array($size, [20, 32], true) : $sum === 0x2BC830A3 && $data[0] <= 16 && $size >= 2 && $size <= 40;

        return $good ? ['bc' => 'bitcoin', 'ltc' => 'litecoin'][$name] : null;
    }
}
