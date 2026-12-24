<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/**
 * Lane long-posts (W-0749): the mail about a new public article. It is plain text. It carries the
 * link to the article and the link that stops the mail, in the text and in the List-Unsubscribe header.
 */
class NewArticleMail extends Mailable
{
    use Queueable;

    public function __construct(
        public readonly string $writer,
        public readonly string $articleTitle,
        public readonly string $summary,
        public readonly string $articleUrl,
        public readonly string $unsubscribeUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: mb_substr(__('New article from :writer: :article_title', ['writer' => $this->writer, 'article_title' => $this->articleTitle]), 0, 200));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.article-new');
    }

    public function headers(): Headers
    {
        return new Headers(text: ['List-Unsubscribe' => '<'.$this->unsubscribeUrl.'>']);
    }
}
