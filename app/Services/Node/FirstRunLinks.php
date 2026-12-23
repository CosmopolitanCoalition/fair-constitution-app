<?php

namespace App\Services\Node;

use App\Services\Federation\InstanceIdentityService;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * W-0612 - the first run names the node for other nodes and turns links on.
 *
 * The link name is the name of this box in the community tree (instance_settings.tree_name). The
 * signed reach document gives it (ReachDocument). A new box that joins nothing has a name of one
 * place, for example "smith-home". A community that this box joins later can place it under its
 * own name.
 *
 * Turning links on makes the node key (InstanceIdentityService) and switches the node channel on
 * (instance_settings.federation_enabled). Links stay a request and an approval (JoinLinks): turning
 * them on lets this box ask and be asked. It shares nothing by itself.
 *
 * W-0773: both run on the account page of the first run (S1.3), not at the finish, because the
 * household and community stages that follow need the node key.
 */
class FirstRunLinks
{
    /** The name used when neither the address nor the machine gives a usable one. */
    public const FALLBACK = 'my-node';

    public function __construct(
        private readonly ReachDocument $reach,
        private readonly InstanceIdentityService $identity,
    ) {}

    /** True when this box has the columns the link step writes. */
    public static function available(): bool
    {
        try {
            if (! Schema::hasTable('instance_settings')) {
                return false;
            }
            foreach (['tree_name', 'federation_enabled', 'server_id', 'public_key', 'private_key_encrypted'] as $column) {
                if (! Schema::hasColumn('instance_settings', $column)) {
                    return false;
                }
            }

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * A safe default link name made from the host name: the address the browser used, then the
     * name of the machine, then the node name the owner typed. A local address, a bare number and
     * a container id are skipped.
     */
    public static function defaultName(?string $requestHost, ?string $nodeName = null): string
    {
        $machine = function_exists('gethostname') ? (string) gethostname() : '';
        foreach ([(string) $requestHost, $machine, (string) $nodeName] as $candidate) {
            $label = self::label($candidate);
            if ($label !== null) {
                return $label;
            }
        }

        return self::FALLBACK;
    }

    /** One tree label made from a host name or a plain name, or null when nothing usable is left. */
    public static function label(string $text): ?string
    {
        $text = strtolower(trim($text));
        if ($text === '' || filter_var(trim($text, '[]'), FILTER_VALIDATE_IP) !== false) {
            return null;
        }
        // A host name gives its first place: "home.example.org" gives "home".
        if (preg_match('/^[a-z0-9.-]+$/', $text) === 1 && str_contains($text, '.')) {
            $text = explode('.', $text)[0];
        }
        $label = trim((string) preg_replace('/-+/', '-', (string) preg_replace('/[^a-z0-9]+/', '-', $text)), '-');
        $label = trim(substr($label, 0, 63), '-');
        if ($label === '' || in_array($label, ['localhost', 'local', 'app', 'www'], true)) {
            return null;
        }
        // A container id (12 or 64 hex characters) or a number alone is not a name a person chose.
        if (preg_match('/^[0-9a-f]{12}$|^[0-9a-f]{64}$|^[0-9-]+$/', $label) === 1) {
            return null;
        }

        return ReachDocument::normalizeName($label);
    }

    /** The saved link name, or null when none is saved or the box cannot hold one. */
    public function current(): ?string
    {
        return self::available() ? $this->reach->treeName() : null;
    }

    /**
     * Saves the link name the owner gave. An empty text keeps the saved name, or saves the default.
     * Returns the saved name. Throws InvalidArgumentException when the text is not a valid name.
     */
    public function saveName(?string $name, ?string $requestHost, ?string $nodeName, ?string $actorId): ?string
    {
        if (! self::available()) {
            return null;
        }
        $text = trim((string) $name);
        if ($text === '') {
            return $this->current() ?? $this->reach->setTreeName(self::defaultName($requestHost, $nodeName), $actorId);
        }
        if (ReachDocument::normalizeName($text) === null) {
            throw new InvalidArgumentException(__('Use letters, numbers and hyphens. Put a dot between places.'));
        }

        return $this->reach->setTreeName($text, $actorId);
    }

    /**
     * Turns links on at the account page of the first run (S1.3): the node key exists, the node has a link name
     * and the node channel is on. Returns the link name and whether links are on.
     *
     * @return array{name: string|null, links_on: bool}
     */
    public function turnOn(?string $requestHost, ?string $nodeName, ?string $actorId): array
    {
        if (! self::available()) {
            return ['name' => null, 'links_on' => false];
        }
        $this->identity->ensureIdentity();
        $name = $this->current() ?? $this->reach->setTreeName(self::defaultName($requestHost, $nodeName), $actorId);
        $this->identity->setEnabled(true);
        // The served document is made again, so it answers with the name and the links that are on now.
        $this->reach->forgetEnvelope();

        return ['name' => $name, 'links_on' => true];
    }
}
