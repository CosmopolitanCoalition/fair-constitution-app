<?php

namespace App\Services\Publishing;

/**
 * Lane post-queue (W-0642). A platform adapter for tests. It calls no outside service.
 *
 * It keeps every post it was asked to send. failTimes() makes the next sends fail with a sentence
 * that allows a retry. refuse() makes every send fail with no retry.
 */
class FakePlatformAdapter extends RuleCheckedAdapter
{
    /** @var list<array{id: ?string, text: string, files: int, account: string}> the posts it was asked to send, oldest first */
    public array $sent = [];

    /** @var int how many sends were attempted */
    public int $calls = 0;

    private int $failures = 0;

    private ?string $refusal = null;

    public function __construct(private readonly string $platform)
    {
        parent::__construct(new PlatformRules);
    }

    /** A test keeps one fake for the whole test, so the rules are read fresh at each check. */
    protected function ruleBook(): PlatformRules
    {
        return app(PlatformRules::class);
    }

    public function name(): string
    {
        return $this->platform;
    }

    /** The next $n sends fail with a sentence that allows a retry. */
    public function failTimes(int $n): static
    {
        $this->failures = max(0, $n);

        return $this;
    }

    /** Every send fails with this sentence and no retry. */
    public function refuse(string $sentence): static
    {
        $this->refusal = $sentence;

        return $this;
    }

    public function send(PostDraft $draft, PostCredential $credential): PostResult
    {
        $this->calls++;
        if ($this->refusal !== null) {
            return PostResult::failed($this->refusal, false);
        }
        if ($this->failures > 0) {
            $this->failures--;

            return PostResult::failed(__('The test platform did not answer.'));
        }
        $this->sent[] = ['id' => $draft->id, 'text' => $draft->text, 'files' => count($draft->attachments), 'account' => $credential->accountRef];

        return PostResult::sent('fake-'.count($this->sent), 'https://platform.example.test/post/'.count($this->sent));
    }
}
