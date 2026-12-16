<?php

namespace App\Services\Integrations;

use App\Support\CredentialTypes;

/**
 * Lane setup-recipes (W-0561). The guided setups, read from resources/js/lib/setupRecipes.json.
 * The page reads the same file, so the server and the page never disagree on the steps.
 *
 * "services" has one recipe for each service on the connected services page (Integrations::catalog
 * and the connector templates). "node" has one recipe for each service of the node itself that is
 * set on another page: the tunnel, the call server, the stream server, the chat server, phone
 * notifications, and a mailbox for reading or sending.
 *
 * A step has a kind:
 *   need     what the person needs before the start (always first)
 *   read     the person does something at the provider and ticks it
 *   fields   the person enters the values on this page; "fields" names them ("secret" is the key box)
 *   sign_in  the person signs in at the provider (services with an account sign-in)
 *   check    the node calls the service's own test and says in plain words what failed
 *   pick     the person picks the TV that Home Assistant offers
 *   sync     the node copies calendar and contacts now
 *   open     the person enters the values on another page of this node; "fields" names them there
 *   finish   what works now (always last)
 */
final class SetupRecipes
{
    public const KINDS = ['need', 'read', 'fields', 'sign_in', 'check', 'pick', 'sync', 'open', 'finish'];

    /** Kinds whose title and body are shared by every recipe. */
    public const COMMON = ['need', 'fields', 'sign_in', 'check', 'pick', 'sync', 'finish'];

    /** The prefix of every word of the guided setups in c_personal.json. */
    public const PREFIX = 'srp_';

    private static ?array $data = null;

    public static function path(): string
    {
        return resource_path('js/lib/setupRecipes.json');
    }

    /** @return array{services: array<string, array>, node: array<string, array>} */
    public static function data(): array
    {
        if (self::$data === null) {
            $read = json_decode((string) @file_get_contents(self::path()), true);
            self::$data = ['services' => (array) ($read['services'] ?? []), 'node' => (array) ($read['node'] ?? [])];
        }

        return self::$data;
    }

    /** The recipe of one connected service. A second account ("telegram.work") uses the recipe of its service. */
    public static function service(string $key): ?array
    {
        $recipe = self::data()['services'][Integrations::base($key)] ?? null;

        return is_array($recipe) ? $recipe : null;
    }

    public static function node(string $id): ?array
    {
        $recipe = self::data()['node'][$id] ?? null;

        return is_array($recipe) ? $recipe : null;
    }

    /**
     * Setup flow wave V2 (W-0781, W-0778): the help tiles of S1.5, in the order the page shows them.
     * Each recipe names the tiles it serves ("tiles" in setupRecipes.json).
     */
    public const TILES = ['calendar_mail', 'home_devices', 'films_music', 'posts_streams', 'phone_texts', 'work_money', 'community'];

    /** The parts of the Connect step a recipe can belong to ("page" in setupRecipes.json). */
    public const PAGES = ['no_account', 'token', 'provider_app', 'devices', 'monitoring', 'reach', 'server_tools'];

    /** True when this person may see the recipe: operator-only recipes for the owner only, setup-hidden recipes never in the flow. */
    public static function visibleTo(?array $recipe, bool $owner, bool $setup = true): bool
    {
        if ($recipe === null) {
            return false;
        }
        if (! empty($recipe['operator_only']) && ! $owner) {
            return false;
        }

        return ! ($setup && ! empty($recipe['setup_hidden']));
    }

    /**
     * The cards of one part of the Connect step. The page holds the same rule
     * (resources/js/lib/connectCards.js arrange): with no tiles chosen the file order stays; with
     * tiles chosen the cards that serve a chosen tile come first, by the first chosen tile they
     * serve, and the rest fold under 'More'. A later_more recipe folds under 'More' for a person
     * who is not the owner.
     *
     * @param  list<string>  $tiles
     * @return array{shown: list<string>, more: list<string>}
     */
    public static function arrange(string $family, ?string $page, array $tiles, bool $owner, bool $setup = true): array
    {
        $recipes = self::data()[$family] ?? [];
        $chosen = array_values(array_filter($tiles, fn ($t) => in_array($t, self::TILES, true)));
        $shown = [];
        $more = [];
        $order = 0;
        foreach ($recipes as $id => $recipe) {
            if (($page !== null && ($recipe['page'] ?? null) !== $page) || ! self::visibleTo($recipe, $owner, $setup)) {
                continue;
            }
            $order++;
            if (! empty($recipe['later_more']) && ! $owner) {
                $more[] = (string) $id;

                continue;
            }
            if ($chosen === []) {
                $shown[] = ['id' => (string) $id, 'rank' => 0, 'order' => $order];

                continue;
            }
            $rank = PHP_INT_MAX;
            foreach ((array) ($recipe['tiles'] ?? []) as $tile) {
                $at = array_search($tile, $chosen, true);
                if ($at !== false && $at < $rank) {
                    $rank = $at;
                }
            }
            if ($rank === PHP_INT_MAX) {
                $more[] = (string) $id;
            } else {
                $shown[] = ['id' => (string) $id, 'rank' => $rank, 'order' => $order];
            }
        }
        usort($shown, fn ($a, $b) => [$a['rank'], $a['order']] <=> [$b['rank'], $b['order']]);

        return ['shown' => array_column($shown, 'id'), 'more' => $more];
    }

    /**
     * The help tiles a person chose in S1.5, in their order, or [] when none is stored.
     * The answer of S1.5 is kept as the summary of the person's step row (setup_progress, step S1.5):
     * a JSON list or a comma list of tile ids. Unknown words are left out.
     *
     * @return list<string>
     */
    public static function tilesOf(?string $userId): array
    {
        if ($userId === null) {
            return [];
        }
        $summary = rescue(function () use ($userId) {
            if (! \Illuminate\Support\Facades\Schema::hasTable('setup_progress')) {
                return null;
            }

            return \Illuminate\Support\Facades\DB::table('setup_progress')
                ->where('scope', 'person')->where('subject', $userId)->where('step_id', 'S1.5')->value('summary');
        }, null, false);

        return self::parseTiles(is_string($summary) ? $summary : null);
    }

    /** @return list<string> the known tile ids of a stored S1.5 answer, in order, each once */
    public static function parseTiles(?string $summary): array
    {
        if ($summary === null || trim($summary) === '') {
            return [];
        }
        $decoded = json_decode($summary, true);
        if (is_array($decoded)) {
            $words = isset($decoded['tiles']) && is_array($decoded['tiles']) ? $decoded['tiles'] : $decoded;
        } else {
            $words = preg_split('/[\s,;]+/', $summary) ?: [];
        }
        $out = [];
        foreach ($words as $word) {
            $word = is_string($word) ? trim($word) : '';
            if (in_array($word, self::TILES, true) && ! in_array($word, $out, true)) {
                $out[] = $word;
            }
        }

        return $out;
    }

    /**
     * The fields of the form a node recipe sends the person to. Read from the code that owns each form.
     *
     * @return list<string>|null
     */
    public static function nodeFormFields(string $form): ?array
    {
        if (in_array($form, ['imap', 'smtp'], true)) {
            // The credential form on /connections: the details of the type and the secret part.
            $type = CredentialTypes::find($form);

            return $type === null ? null : array_merge(array_column($type['fields'], 'key'), ['secret']);
        }

        return match ($form) {
            // PublicAccessController::save takes method, host and token.
            'public_access' => ['method', 'host', 'token'],
            default => null,
        };
    }

    /**
     * Every word key a recipe uses, without the namespace. The page builds the same keys.
     *
     * @return list<string>
     */
    public static function wordKeys(string $id, array $recipe, bool $node): array
    {
        $p = self::PREFIX;
        $keys = [$p.$id.'_need', $p.$id.'_done'];
        if ($node) {
            $keys[] = $p.$id.'_name';
        }
        foreach ($recipe['steps'] ?? [] as $step) {
            $kind = (string) ($step['kind'] ?? '');
            if (in_array($kind, self::COMMON, true)) {
                $keys[] = $p.'step_'.$kind.'_t';
                if (! in_array($kind, ['need', 'finish'], true)) {
                    $keys[] = $p.'step_'.$kind.'_b';
                }
            } else {
                $keys[] = $p.$id.'_'.($step['key'] ?? '').'_t';
                $keys[] = $p.$id.'_'.($step['key'] ?? '').'_b';
            }
            foreach ($step['fields'] ?? [] as $field) {
                $keys[] = $p.$id.'_f_'.$field;
            }
        }

        return array_values(array_unique($keys));
    }
}
