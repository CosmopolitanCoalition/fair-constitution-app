<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Lane long-posts (W-0749): the mail that asks a reader to confirm the address before any article
 * mail is sent to it. It is plain text. Nothing is sent to the address until the link is opened.
 */
class ArticleMailConfirm extends Mailable
{
    use Queueable;

    public function __construct(
        public readonly string $writer,
        public readonly string $confirmUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: mb_substr(__('Confirm: new articles from :writer', ['writer' => $this->writer]), 0, 200));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.article-confirm');
    }
}
