<?php

namespace App\Services\Flows\Practice;

use Illuminate\Support\Testing\Fakes\MailFake;

/** Lane GF2: the mailer of a rehearsal. No mail leaves; each message is counted once. */
final class HeldMail extends MailFake
{
    /** @var array<int|string, true> */
    public array $held = [];

    private function hold(mixed $view): void
    {
        $this->held[is_object($view) ? spl_object_id($view) : 'raw-'.count($this->held)] = true;
    }

    public function send($view, array $data = [], $callback = null)
    {
        $this->hold($view);

        return parent::send($view, $data, $callback);
    }

    public function sendNow($mailable, array $data = [], $callback = null)
    {
        $this->hold($mailable);

        return parent::sendNow($mailable, $data, $callback);
    }

    public function queue($view, $queue = null)
    {
        $this->hold($view);

        return parent::queue($view, $queue);
    }

    public function later($delay, $view, $queue = null)
    {
        $this->hold($view);

        return parent::later($delay, $view, $queue);
    }

    public function raw($text, $callback)
    {
        $this->hold(null);

        return null;
    }
}
