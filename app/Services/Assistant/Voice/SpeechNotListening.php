<?php

namespace App\Services\Assistant\Voice;

use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * No connection to a speech service. The service is still starting, or this box does not have it. The box
 * cannot tell the two apart, so time decides: for assistant.voice.starting_minutes after the first failed
 * connection the service counts as starting. The time of that first failure is in the cache until a
 * connection is made. An error after a connection is another error, not this one.
 */
class SpeechNotListening extends RuntimeException
{
    /** Seconds until the page asks again while the service is starting. */
    public const RETRY_SECONDS = 5;

    /** The time of the first failure is forgotten this many seconds after the last failure. */
    private const KEEP_SECONDS = 86400;

    private function __construct(string $message, public readonly int $since, public readonly bool $first)
    {
        parent::__construct($message);
    }

    /** A connection failed: keeps the time of the first failure. */
    public static function at(string $host, int $port): self
    {
        $kept = Cache::get(self::key($host, $port));
        $since = $kept === null ? now()->getTimestamp() : (int) $kept;
        Cache::put(self::key($host, $port), $since, self::KEEP_SECONDS);

        return new self(__('The speech service at :host::port did not answer.', ['host' => $host, 'port' => $port]), $since, $kept === null);
    }

    /** A connection was made: the next failure is a first one again. */
    public static function clear(string $host, int $port): void
    {
        Cache::forget(self::key($host, $port));
    }

    public function starting(): bool
    {
        return now()->getTimestamp() - $this->since < 60 * (int) config('assistant.voice.starting_minutes', 10);
    }

    private static function key(string $host, int $port): string
    {
        return 'speech-not-listening:'.$host.':'.$port;
    }
}
