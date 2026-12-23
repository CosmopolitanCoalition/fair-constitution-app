<?php

namespace App\Services\NodeMail;

use Illuminate\Support\Str;

/**
 * Lane node-mail (W-0501): the configuration of the mail container, made from the domain data of
 * this node, and the shared secret the container sends with each call to the app.
 *
 * The files are written to storage/app/mail. The container reads them at start and again when they
 * change (docker/mail/entrypoint.sh):
 *
 *   domains       the mail domains of this node, one on each line. Mail for any other domain is refused.
 *   own_senders   the same domains as an access list. A client inside the box may send only from them.
 *   settings.env  the host name, the size limit and the address of the app inside the box network.
 *   inbound.secret  the shared secret, made once.
 *
 * Recipients are not listed in a file. The container asks the app for each recipient while the
 * sender is still connected (NodeMailInbox::check), so a new address works at once.
 */
class NodeMailConfig
{
    public function __construct(
        private readonly NodeMailDomains $domains,
        private readonly NodeMailSettings $settings,
    ) {}

    public function dir(): string
    {
        return storage_path((string) config('nodemail.dir', 'app/mail'));
    }

    /** The shared secret: the one in the .env file, or the one in the secret file. Empty when neither is set. */
    public function secret(): string
    {
        $env = trim((string) config('nodemail.inbound_secret', ''));
        if ($env !== '') {
            return $env;
        }
        $file = $this->dir().DIRECTORY_SEPARATOR.'inbound.secret';

        return is_file($file) ? trim((string) @file_get_contents($file)) : '';
    }

    /**
     * The files, by name. The secret file is not in this list.
     *
     * @return array<string, string>
     */
    public function files(): array
    {
        $domains = $this->domains->all();
        $host = $this->domains->mailHost() ?? 'localhost';
        $settings = [
            'MAIL_HOSTNAME='.$host,
            'MESSAGE_SIZE_LIMIT='.($this->settings->limit('max_message_kb') * 1024),
            'APP_URL='.rtrim((string) config('nodemail.app_url', 'http://nginx'), '/'),
            'MAIL_ENABLED='.($this->settings->enabled() ? '1' : '0'),
        ];

        return [
            'domains' => implode("\n", $domains)."\n",
            'own_senders' => implode("\n", array_map(fn ($d) => $d.' OK', $domains))."\n",
            'settings.env' => implode("\n", $settings)."\n",
        ];
    }

    /**
     * Writes the files that changed, and the secret when there is none. Returns the names written.
     *
     * @return list<string>
     */
    public function write(): array
    {
        $dir = $this->dir();
        if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
            throw new \RuntimeException(__('The folder could not be made: :dir', ['dir' => $dir]));
        }
        $written = [];
        foreach ($this->files() as $name => $text) {
            $path = $dir.DIRECTORY_SEPARATOR.$name;
            if (is_file($path) && (string) @file_get_contents($path) === $text) {
                continue;
            }
            if (@file_put_contents($path, $text) === false) {
                throw new \RuntimeException(__('The file could not be written: :path', ['path' => $path]));
            }
            $written[] = $name;
        }
        $secretFile = $dir.DIRECTORY_SEPARATOR.'inbound.secret';
        if (trim((string) config('nodemail.inbound_secret', '')) === '' && ! is_file($secretFile)) {
            if (@file_put_contents($secretFile, Str::random(48)."\n") === false) {
                throw new \RuntimeException(__('The file could not be written: :secret_file', ['secret_file' => $secretFile]));
            }
            @chmod($secretFile, 0640);
            $written[] = 'inbound.secret';
        }

        return $written;
    }
}
