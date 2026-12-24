<?php

namespace App\Services\Articles;

use App\Support\ReaderLanguage;
use App\Jobs\SendArticleMail;
use App\Mail\ArticleMailConfirm;
use App\Mail\NewArticleMail;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Lane long-posts (W-0749): new public articles by mail.
 *
 * A reader leaves an address on a public article. A mail with a confirmation link goes to it, and
 * nothing else is sent until the link is opened. Every article mail carries a link that stops the
 * mail. The address is stored encrypted, and the writer sees only a count, never an address.
 *
 * The mail goes out through this node's own mail line: the mailer the node is set up with. When no
 * mail line is set up (the mailer only writes a log, or has no sender address), the page says that
 * mail is not available, no address is kept and nothing is queued.
 *
 * Mail goes out from a queued job in bounded batches (SendArticleMail). Only a public article is
 * mailed, and only once.
 */
class ArticleMail
{
    /** A mailer that only writes to a log or drops the mail is not a mail line. */
    private const NOT_A_LINE = ['log', 'null'];

    /** How long a new confirmation mail waits after the last one to the same address. */
    private const RESEND_MINUTES = 10;

    /** How long the confirmation link works. */
    private const CONFIRM_DAYS = 7;

    public function __construct(private readonly Articles $articles) {}

    public function ready(): bool
    {
        return $this->articles->ready() && Schema::hasTable('article_mail_readers') && Schema::hasTable('article_mail_sends');
    }

    /** Is a mail line set up on this node? */
    public function available(): bool
    {
        $mailer = config('mail.default');
        if (! is_string($mailer) || $mailer === '' || in_array($mailer, self::NOT_A_LINE, true)) {
            return false;
        }
        if (! is_array(config('mail.mailers.'.$mailer))) {
            return false;
        }

        return filter_var((string) config('mail.from.address'), FILTER_VALIDATE_EMAIL) !== false && $this->ready();
    }

    /** Mails one run sends at most. Set ARTICLE_MAIL_BATCH in the .env file to change it. */
    public function batch(): int
    {
        return max(1, min(500, (int) env('ARTICLE_MAIL_BATCH', 50)));
    }

    /**
     * A reader asks for the new public articles of the writer of this article. The answer is the
     * same whether the address is new, waiting or confirmed, so it tells nothing about who reads.
     */
    public function ask(?User $by, object $article, string $email): void
    {
        if (! $this->available()) {
            throw new ArticleRefused(__('Mail is not available on this box.'));
        }
        if ((string) $article->scope !== 'public') {
            throw new ArticleRefused(__('Mail is offered for public articles only.'));
        }
        $email = mb_strtolower(trim($email));
        if (mb_strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new ArticleRefused(__('Write a mail address like name@example.org.'));
        }
        $type = (string) $article->writer_type;
        $writerId = (string) $article->writer_id;
        $hash = $this->hash($email);
        $row = DB::table('article_mail_readers')->where('writer_type', $type)->where('writer_id', $writerId)->where('email_hash', $hash)->first();
        if ($row !== null && $row->confirmed_at !== null && $row->unsubscribed_at === null) {
            return;
        }
        if ($row !== null && $row->confirm_sent_at !== null && $row->unsubscribed_at === null
            && now()->subMinutes(self::RESEND_MINUTES)->lt(\Illuminate\Support\Carbon::parse((string) $row->confirm_sent_at))) {
            return;
        }
        $id = $row !== null ? (string) $row->id : (string) Str::uuid();
        if ($row === null) {
            try {
                DB::table('article_mail_readers')->insert([
                    'id' => $id, 'writer_type' => $type, 'writer_id' => $writerId, 'email' => Crypt::encryptString($email), 'email_hash' => $hash,
                    'user_id' => $by?->getKey(), 'confirm_sent_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ] + self::language());
            } catch (\Illuminate\Database\QueryException) {
                // The same address arrived twice at once. The first request sends the mail.
                return;
            }
        } else {
            // An address that stopped the mail asks again: it confirms again before any mail is sent.
            DB::table('article_mail_readers')->where('id', $id)->update([
                'email' => Crypt::encryptString($email), 'confirmed_at' => null, 'unsubscribed_at' => null, 'confirm_sent_at' => now(),
                'updated_at' => now(), 'user_id' => $by?->getKey() ?? $row->user_id,
            ] + self::language());
        }
        $link = URL::temporarySignedRoute('articles.mail.confirm', now()->addDays(self::CONFIRM_DAYS), ['reader' => $id]);
        try {
            Mail::to($email)->send(new ArticleMailConfirm($this->articles->writerName($type, $writerId), $link));
        } catch (\Throwable $e) {
            // The mail line refused the mail. The reader may ask again at once, and the answer stays the same.
            report($e);
            DB::table('article_mail_readers')->where('id', $id)->update(['confirm_sent_at' => null, 'updated_at' => now()]);
        }
    }

    /** Confirms an address. False when the reader is gone. */
    public function confirm(string $readerId): bool
    {
        if (! $this->ready() || ! Str::isUuid($readerId)) {
            return false;
        }

        return DB::table('article_mail_readers')->where('id', strtolower($readerId))->whereNull('unsubscribed_at')
            ->update(['confirmed_at' => now(), 'updated_at' => now()]) > 0
            || DB::table('article_mail_readers')->where('id', strtolower($readerId))->whereNotNull('confirmed_at')->exists();
    }

    /** Stops all article mail to this address from this writer. The address is removed from the row. */
    public function stop(string $readerId): bool
    {
        if (! $this->ready() || ! Str::isUuid($readerId)) {
            return false;
        }
        $id = strtolower($readerId);
        $changed = DB::table('article_mail_readers')->where('id', $id)
            ->update(['email' => '', 'unsubscribed_at' => now(), 'confirmed_at' => null, 'updated_at' => now()]);
        DB::table('article_mail_sends')->where('reader_id', $id)->where('status', 'queued')->update(['status' => 'skipped', 'error' => 'stopped']);

        return $changed > 0;
    }

    /** The number of confirmed addresses of a writer. The writer sees this count and nothing else. */
    public function count(string $type, string $id): int
    {
        return $this->ready() ? DB::table('article_mail_readers')->where('writer_type', $type)->where('writer_id', $id)
            ->whereNotNull('confirmed_at')->whereNull('unsubscribed_at')->count() : 0;
    }

    /** After a publish: a public article that was never mailed is queued once. Nothing is queued without a mail line. */
    public function afterPublish(object $article): bool
    {
        if ((string) $article->scope !== 'public' || $article->mail_queued_at !== null || ! $this->available()) {
            return false;
        }
        $claimed = DB::table('feed_posts')->where('id', $article->id)->whereNull('mail_queued_at')->update(['mail_queued_at' => now()]);
        if ($claimed !== 1) {
            return false;
        }
        SendArticleMail::dispatch((string) $article->id);

        return true;
    }

    /**
     * One bounded run for one article: queue the next batch of confirmed addresses, then send the
     * next batch of queued mail. Answers true when work is left for another run.
     */
    public function step(string $postId): bool
    {
        if (! $this->ready() || ! Str::isUuid($postId)) {
            return false;
        }
        $batch = $this->batch();
        $article = DB::table('feed_posts')->where('id', $postId)->where('kind', 'article')->whereNull('deleted_at')->first();
        if ($article === null || (string) $article->scope !== 'public' || $article->taken_down_at !== null) {
            // The article is no longer public. Its waiting mail is not sent.
            DB::table('article_mail_sends')->where('post_id', $postId)->where('status', 'queued')->update(['status' => 'skipped', 'error' => 'not public']);

            return false;
        }
        if (! $this->available()) {
            return false;
        }

        $readers = DB::table('article_mail_readers as r')->where('r.writer_type', $article->writer_type)->where('r.writer_id', $article->writer_id)
            ->whereNotNull('r.confirmed_at')->whereNull('r.unsubscribed_at')
            ->whereNotExists(fn ($s) => $s->select(DB::raw(1))->from('article_mail_sends as s')->whereColumn('s.reader_id', 'r.id')->where('s.post_id', $postId))
            ->orderBy('r.id')->limit($batch)->pluck('r.id');
        foreach ($readers as $readerId) {
            DB::table('article_mail_sends')->insertOrIgnore(['id' => (string) Str::uuid(), 'post_id' => $postId, 'reader_id' => (string) $readerId, 'status' => 'queued', 'created_at' => now()]);
        }

        $sends = DB::table('article_mail_sends')->where('post_id', $postId)->where('status', 'queued')->orderBy('created_at')->orderBy('id')->limit($batch)->get(['id', 'reader_id']);
        $writer = $this->articles->writerName((string) $article->writer_type, (string) $article->writer_id);
        $url = rtrim((string) config('app.url'), '/').'/articles/'.$article->article_slug;
        foreach ($sends as $send) {
            $reader = DB::table('article_mail_readers')->where('id', $send->reader_id)->first();
            if ($reader === null || $reader->confirmed_at === null || $reader->unsubscribed_at !== null) {
                DB::table('article_mail_sends')->where('id', $send->id)->update(['status' => 'skipped', 'error' => 'not confirmed']);

                continue;
            }
            try {
                $email = Crypt::decryptString((string) $reader->email);
                $stop = URL::signedRoute('articles.mail.stop', ['reader' => (string) $reader->id]);
                // Lane reader-language: the mail is in the language the reader asked in, else of the reader's account, else of the box.
                Mail::to($email)->locale(self::languageOf($reader))->send(new NewArticleMail($writer, (string) $article->title, (string) ($article->summary ?? ''), $url, $stop));
                DB::table('article_mail_sends')->where('id', $send->id)->update(['status' => 'sent', 'sent_at' => now()]);
            } catch (\Throwable $e) {
                DB::table('article_mail_sends')->where('id', $send->id)->update(['status' => 'failed', 'error' => mb_substr(class_basename($e).': '.$e->getMessage(), 0, 200)]);
            }
        }

        return $readers->count() >= $batch || $sends->count() >= $batch;
    }

    /**
     * Lane reader-language: the language of the page on which the reader asks, kept on the row. On a
     * box whose table has no language column yet nothing is kept. Only a yes is remembered.
     *
     * @return array{locale?: string}
     */
    private static function language(): array
    {
        static $there = [];
        $c = DB::getDefaultConnection();
        $there[$c] = ($there[$c] ?? false) ?: Schema::hasColumn('article_mail_readers', 'locale');

        return $there[$c] ? ['locale' => (string) app()->getLocale()] : [];
    }

    /** The language of one reader: the one kept on the row, else of the reader's account, else of the box. */
    public static function languageOf(object $reader): string
    {
        $kept = $reader->locale ?? null;

        return is_string($kept) && $kept !== '' && ReaderLanguage::known($kept) ? $kept : ReaderLanguage::of($reader->user_id ?? null);
    }

    /** The key that finds a repeat request for the same address. It is keyed, so it cannot be looked up from a list of addresses. */
    private function hash(string $email): string
    {
        return hash_hmac('sha256', $email, (string) config('app.key'));
    }
}
