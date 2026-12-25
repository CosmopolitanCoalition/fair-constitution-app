<?php

namespace App\Services\Credentials;

use App\Services\Integrations\Integrations;

/**
 * W-0509. The named uses of an outside service inside Statecraft, and the moment that decides them.
 *
 * A connected service is used in one of three named ways:
 *   connect          the person uses it from their own pages, and the node copies their account for them
 *   assistant_tools  the person's assistant uses it: a tool or a voice command
 *   routines         the person's routines use it
 *
 * The use in force is set around a piece of work with within(). Integrations::load reads it, checks
 * that the connection allows it, and opens the credential through CredentialAccess with that use.
 * A use the person did not give is refused. The refusal is noted here, so the caller answers with
 * one plain sentence that names the missing permission and the page where it is changed.
 *
 * A connection keeps its allowed uses in its settings under "_uses". With no "_uses" every named use
 * is allowed, so a connection made before this change keeps working as before.
 */
final class ServiceUses
{
    public const CONNECT = 'connect';

    public const ASSISTANT_TOOLS = 'assistant_tools';

    public const ROUTINES = 'routines';

    /**
     * W-1114: paid ads on the ad account behind this connection. It is no named use of the services page: it is
     * off until the person switches it on in the ads ("_ads" of the settings), also for a connection of before.
     */
    public const ADS = 'ads';

    /** The uses a person can switch for each connection, in the order the page shows them. */
    public const NAMED = [self::CONNECT, self::ASSISTANT_TOOLS, self::ROUTINES];

    /** The page where a person sees every service with its scopes and changes its uses. */
    public const PAGE = '/connections#cns-services';

    /** Connections that are not an outside account: the assistant's own model and the media folder on this box. Their use is fixed. */
    public const FIXED = ['model', 'local_model', 'media'];

    /** The use in force for the work that runs now. Null outside within(). */
    private static ?string $current = null;

    /** @var list<string> the refusals noted inside the work that runs now */
    private static array $refusals = [];

    /** The use in plain words, as the page and the refusal sentence name it. */
    public static function label(string $use): string
    {
        return match ($use) {
            self::CONNECT => __('Your own pages'),
            self::ASSISTANT_TOOLS => __('Your assistant'),
            self::ROUTINES => __('Your routines'),
            self::ADS => __('Paid ads'),
            CredentialAccess::ASSISTANT => __('Your assistant\'s answers'),
            default => $use,
        };
    }

    /** The use in force. A call made outside within() is the person's own use from a page. */
    public static function current(): string
    {
        return self::$current ?? self::CONNECT;
    }

    /**
     * Runs the work with this use in force and gives back what the work returned.
     * $refusal receives the first refusal noted during the work, or null.
     * A routine stays a routine when one of its steps runs an assistant tool.
     */
    public static function within(string $use, callable $work, ?string &$refusal = null): mixed
    {
        $previous = self::$current;
        self::$current = $previous === self::ROUTINES && $use === self::ASSISTANT_TOOLS ? self::ROUTINES : $use;
        $mark = count(self::$refusals);
        try {
            return $work();
        } finally {
            $refusal = self::$refusals[$mark] ?? null;
            self::$current = $previous;
            if ($previous === null) {
                // The outermost work ended. A long-running worker keeps no list from one piece of work to the next.
                self::$refusals = [];
            }
        }
    }

    /**
     * An assistant tool's answer. When the tool met a service it may not use, the answer is the plain refusal.
     *
     * @return array{text: string, data: array<string, mixed>}
     */
    public static function forTool(callable $work): array
    {
        $result = self::within(self::ASSISTANT_TOOLS, $work, $no);
        if ($no !== null) {
            $result = ['text' => $no, 'data' => ['refused' => true, 'page' => self::PAGE] + (array) ($result['data'] ?? [])];
        }

        return $result;
    }

    /** A spoken command's answer. When the command met a service it may not use, the answer is the plain refusal. */
    public static function forWords(callable $work): ?string
    {
        $said = self::within(self::ASSISTANT_TOOLS, $work, $no);

        return $no !== null && $said !== null ? $no : $said;
    }

    /** Does the connection allow this use? A use outside the named list is decided by CredentialAccess alone. */
    public static function allows(array $config, string $provider, string $use): bool
    {
        if ($use === self::ADS) {
            return ($config['_ads'] ?? false) === true;
        }
        if (in_array(Integrations::base($provider), self::FIXED, true) || ! in_array($use, self::NAMED, true)) {
            return true;
        }
        $set = $config['_uses'] ?? null;

        return ! is_array($set) || in_array($use, $set, true);
    }

    /**
     * Notes one refusal and returns its sentence. $why is "connection" when the person switched the use
     * off for this service, or "grant" when the credential is shared without that use.
     */
    public static function refuse(string $provider, string $use, string $why, ?string $owner = null): string
    {
        $name = (string) (Integrations::provider($provider)['name'] ?? $provider);
        $who = match ($use) {
            self::ASSISTANT_TOOLS => __('Your assistant'),
            self::ROUTINES => __('Your routines'),
            default => __('This page'),
        };
        $sentence = $why === 'grant'
            ? __(':who may not use :name. The credential is shared with you without the permission ":use". Ask :value to give it. See :page.', ['who' => $who, 'name' => $name, 'use' => self::label($use), 'value' => $owner ?: __('its owner'), 'page' => self::PAGE])
            : __(':who may not use :name. The permission ":use" is off for this service. You can turn it on at :page.', ['who' => $who, 'name' => $name, 'use' => self::label($use), 'page' => self::PAGE]);
        // Outside within() nobody reads the list, so nothing is kept.
        if (self::$current !== null) {
            self::$refusals[] = $sentence;
        }

        return $sentence;
    }
}
