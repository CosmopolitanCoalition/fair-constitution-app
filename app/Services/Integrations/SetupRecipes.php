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
