<?php

namespace App\Jobs;

use App\Services\NodeMail\PasswordResetByMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * W-0683: looks up the address of one "forgot password" request and mails the link. It runs apart from
 * the page, so the page answers in the same time whether the address has an account or not. The
 * payload is encrypted, because it holds the address.
 */
class SendPasswordLink implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public function __construct(private readonly string $email, private readonly string $requestId) {}

    public function handle(PasswordResetByMail $reset): void
    {
        $reset->deliver($this->email, $this->requestId);
    }
}
