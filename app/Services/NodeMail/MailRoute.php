<?php

namespace App\Services\NodeMail;

use App\Models\User;
use App\Services\Address\AddressBook;
use App\Services\Messages\MessageTransport;
use Illuminate\Support\Str;

/**
 * Lane node-mail (W-0501): which way one address text is reached. The same text works on and off
 * the mesh.
 *
 *   here  the address is held on this node. The message is stored in the inbox at once.
 *   mesh  the address is held on another node, and the sender has an approved link to that node
 *         that carries messages (MessageTransport). The message goes over the signed peer channel.
 *   mail  every other mail address. The message goes out through the node's mail server.
 *   none  the text is not an address that can be reached.
 *
 * This class adds no address scheme. It reads the address model (AddressBook::resolve) and the
 * message transport that the conversations already use. The answer says where to send. It gives no
 * right to any data.
 */
class MailRoute
{
    public function __construct(
        private readonly NodeMailDomains $domains,
        private readonly AddressBook $book,
        private readonly MessageTransport $transport,
    ) {}

    /**
     * @return array{way: string, address: string, users?: list<string>, hosted?: string, server_id?: string}
     */
    public function route(User $from, string $address): array
    {
        $address = trim($address, " \t\r\n<>");
        $here = $this->domains->recipient($address);
        if ($here['state'] === 'ok') {
            return ['way' => 'here', 'address' => mb_strtolower($address), 'users' => $here['users'] ?? []] + (empty($here['hosted']) ? [] : ['hosted' => $here['hosted']]);
        }

        // An address of the mesh that another node holds goes over a link when the sender has one.
        if ($here['state'] === 'relay') {
            try {
                $found = $this->book->resolve($address);
            } catch (\InvalidArgumentException) {
                $found = null;
            } catch (\Throwable $e) {
                report($e);
                $found = null;
            }
            if ($found !== null && $found['owner'] === null && in_array($found['address']['form'] ?? '', ['mailbox', 'unique'], true)) {
                $servers = [];
                foreach ($found['boxes'] as $box) {
                    $server = strtolower((string) ($box['server_id'] ?? ''));
                    if (Str::isUuid($server) && ($box['tier'] ?? '') !== 'this_box') {
                        $servers[] = $server;
                    }
                }
                $route = $servers === [] ? null : $this->transport->route($from, $servers);
                if ($route !== null) {
                    return ['way' => 'mesh', 'address' => mb_strtolower($address), 'server_id' => (string) $route['server_id']];
                }
            }
        }

        $mail = mb_strtolower($address);
        if ($here['state'] === 'relay' && strlen($mail) <= 254 && filter_var($mail, FILTER_VALIDATE_EMAIL) !== false) {
            return ['way' => 'mail', 'address' => $mail];
        }

        return ['way' => 'none', 'address' => $mail];
    }
}
