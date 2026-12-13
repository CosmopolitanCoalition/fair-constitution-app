<?php

namespace App\Services\Admin;

/**
 * One named maintenance action of the node. The catalogue in AdminCommands lists every action.
 * An action is fixed code: it takes no command text. An action that changes something runs only
 * after the owner approves the request that shows its preview.
 */
abstract class AdminAction
{
    /** The fixed name used in requests and in the record. */
    abstract public function id(): string;

    /** A short name for a person. */
    abstract public function name(): string;

    /** One or two plain sentences that say what the action does. */
    abstract public function description(): string;

    /** True when the action changes something on the node. False when it only reads. */
    abstract public function changes(): bool;

    /** Exactly what the node runs for these values. Shown on the approval screen and kept in the record. */
    abstract public function preview(array $args): string;

    /** Does the work and returns plain text for the owner. */
    abstract public function run(array $args): string;

    /**
     * Words in a chat message that ask for this action.
     *
     * @return list<string>
     */
    abstract public function phrases(): array;

    /**
     * The values the action needs, each with a plain label. Most actions need none.
     *
     * @return array<string, string>
     */
    public function fields(): array
    {
        return [];
    }

    /**
     * Returns the checked values. Throws InvalidArgumentException with a plain sentence when a value is missing or wrong.
     *
     * @return array<string, string>
     */
    public function check(array $args): array
    {
        return [];
    }
}
