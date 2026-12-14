<?php

namespace App\Services\Publishing;

/**
 * Lane post-queue (W-0642, W-0644). The base of a platform adapter: the rules and the check come
 * from the platform's rule set, so a platform lane writes only name() and send().
 *
 * A platform with a rule the data cannot say (for example a web address counted as a fixed number
 * of characters) overrides check(), calls parent::check() and adds its own sentences.
 */
abstract class RuleCheckedAdapter implements PlatformAdapter
{
    public function __construct(protected readonly PlatformRules $platformRules) {}

    abstract public function name(): string;

    abstract public function send(PostDraft $draft, PostCredential $credential): PostResult;

    /** The rule book this adapter reads. A long-lived adapter (a test fake) reads a fresh one each time. */
    protected function ruleBook(): PlatformRules
    {
        return $this->platformRules;
    }

    public function kinds(): array
    {
        return array_values((array) ($this->rules()['kinds'] ?? []));
    }

    public function rules(): array
    {
        return $this->ruleBook()->for($this->name()) ?? [];
    }

    public function check(PostDraft $draft): array
    {
        $book = $this->ruleBook();

        return $book->check($draft, $book->for($this->name()));
    }
}
