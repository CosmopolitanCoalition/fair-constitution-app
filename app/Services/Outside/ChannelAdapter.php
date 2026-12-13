<?php

namespace App\Services\Outside;

use Illuminate\Http\Request;

/**
 * One older channel (email, the telephone) behind one door.
 *
 * OutsideThreads is the only caller. An adapter never decides who may send: an outbound message
 * reaches send() only after its owner said yes in a signed-in session. $channel is a row of
 * outside_channels, $thread a row of outside_threads and $message a row of outside_messages.
 */
interface ChannelAdapter
{
    /** The kind this adapter serves: the value of outside_channels.kind. */
    public function kind(): string;

    /**
     * What this channel can do and whether it is ready. Never holds a secret.
     *
     * @return array{kind: string, webhook: bool, calls: string, ready: bool, state: string}
     */
    public function describe(?object $channel = null): array;

    /** True when the signature on a webhook request is right for this channel. */
    public function verify(Request $request, object $channel): bool;

    /**
     * Inbound messages this channel has now. A webhook adapter reads them from the verified request.
     * An adapter that pulls reads its own store and takes no request.
     *
     * @return list<array{address: string, name?: ?string, subject?: ?string, body: string, external_id?: ?string, at?: mixed}>
     */
    public function receive(object $channel, ?Request $request = null): array;

    /**
     * Files a new outbound message for its owner's yes. Nothing leaves the box here.
     *
     * @return array<string, mixed> columns to keep on the message row
     */
    public function hold(object $channel, object $thread, object $message): array;

    /**
     * Sends a message its owner approved.
     *
     * @return array{state: string, error?: string} state is sent, approved, rejected or failed
     */
    public function send(object $channel, object $thread, object $message): array;

    /** Takes back a message its owner discarded before it was sent. */
    public function withdraw(object $message): void;

    /** The state of a message that left this box through another queue, or null when this adapter does not know. */
    public function status(object $message): ?string;

    /**
     * Asks for a voice call to the thread's address.
     *
     * @return array{state: string}
     */
    public function call(object $channel, object $thread): array;
}
