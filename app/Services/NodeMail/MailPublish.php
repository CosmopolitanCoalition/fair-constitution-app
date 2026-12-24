<?php

namespace App\Services\NodeMail;

use App\Services\Federation\NodeRecords;

/**
 * W-0501, W-0824: this box writes the DNS records of its own mail domains, with the key it keeps or with the
 * right it was given (NodeRecords). A record a person made is not changed.
 */
class MailPublish
{
    public function __construct(
        private readonly NodeMailDomains $domains,
        private readonly MailRecords $records,
        private readonly NodeRecords $dns,
    ) {}

    /** May this box write the records of this domain? */
    public function can(string $domain): bool
    {
        return $this->dns->rightFor($domain) !== null;
    }

    /**
     * Writes every record of one domain, or only the signing key ($only = 'dkim'), which proves the domain.
     *
     * @return array{ok: bool, message: string, records: list<array{type: string, host: string, value: string, state: string}>}
     */
    public function one(string $domain, ?string $only = null): array
    {
        $list = array_values(array_filter($this->records->records($domain), fn ($r) => $only === null || $r['about'] === $only));

        return $this->dns->publish(array_map(fn ($r) => ['type' => $r['type'], 'host' => $r['host'], 'value' => $r['value']], $list));
    }

    /**
     * Writes the records of every mail domain this box has a right for.
     *
     * @return array{ok: bool, message: string}
     */
    public function all(?string $only = null): array
    {
        $domains = $this->domains->all();
        if ($domains === []) {
            return ['ok' => false, 'message' => __('This box has no mail name yet. Give the box a name first.')];
        }
        $bad = null;
        $good = null;
        foreach (array_slice($domains, 0, 50) as $domain) {
            // A name under the box has no signing key of its own.
            if ($only !== null && array_filter($this->records->records($domain), fn ($r) => $r['about'] === $only) === []) {
                continue;
            }
            $r = $this->one($domain, $only);
            $r['ok'] ? $good ??= $r['message'] : $bad ??= $domain.': '.$r['message'];
        }

        return ['ok' => $bad === null && $good !== null, 'message' => $bad ?? $good ?? __('Make the signing key of the mail domain first, and put its record in the DNS. It proves that the domain is yours.')];
    }
}
