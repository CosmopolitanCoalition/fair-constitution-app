<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * W-1050: the list of toolkits to make and send, for the print shop the owner of a site named. It is
 * plain text with one CSV file. The addresses are in the file only.
 */
class ToolkitOrderList extends Mailable
{
    use Queueable;

    public function __construct(public readonly string $siteTitle, public readonly int $count, private readonly string $fileName, private readonly string $csv) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: mb_substr(__('Toolkits to make and send: :count, from :site', ['count' => $this->count, 'site' => $this->siteTitle]), 0, 200));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.toolkit-order-list');
    }

    /** @return list<Attachment> */
    public function attachments(): array
    {
        return [Attachment::fromData(fn () => $this->csv, $this->fileName)->withMime('text/csv')];
    }
}
