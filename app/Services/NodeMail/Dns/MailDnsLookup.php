<?php

namespace App\Services\NodeMail\Dns;

/**
 * Lane node-mail (W-0501): reads public DNS records of one name. It is called only when the
 * operator presses Check on the page. A test binds a fake in the container.
 */
interface MailDnsLookup
{
    /**
     * The values of the records of this type (MX or TXT) at the name. An MX value is "priority host".
     * An empty list when the resolver answered and there are none. Null when it gave no answer.
     *
     * @return list<string>|null
     */
    public function records(string $host, string $type): ?array;
}
