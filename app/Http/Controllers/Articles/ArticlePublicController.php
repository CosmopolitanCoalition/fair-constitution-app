<?php

namespace App\Http\Controllers\Articles;

use App\Http\Controllers\Controller;
use App\Services\Articles\ArticleFollowers;
use App\Services\Articles\ArticleMail;
use App\Services\Articles\ArticleRefused;
use App\Services\Articles\Articles;
use App\Services\Feed\PostMedia;
use App\Services\Sites\SitePublic;
use App\Services\Sites\Sites;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lane long-posts (W-0749): the page of one article at /articles/<name>, and the links in article mail.
 *
 * A signed-out visitor reads a public article only. A signed-in reader reads an article of an
 * audience they belong to, as Posts decides. Every other article, a draft and an address that does
 * not exist all answer with the same plain "not found" page. The page is made on the server from
 * Blade: every value a writer wrote is printed escaped, and the page loads no script.
 */
class ArticlePublicController extends Controller
{
    public function __construct(
        private readonly Articles $articles,
        private readonly ArticleFollowers $followers,
        private readonly ArticleMail $mail,
        private readonly SitePublic $sites,
    ) {}

    public function show(Request $request, string $slug): Response
    {
        $row = $this->articles->readable($request->user(), $slug);
        if ($row === null) {
            return $this->sites->missing();
        }
        $base = '/articles/'.$row->article_slug;
        $page = $this->articles->page($row, $base);
        $user = $request->user();
        $nonce = base64_encode(random_bytes(16));
        $html = view('articles.page', [
            'a' => $page,
            'address' => $base,
            'nonce' => $nonce,
            'theme' => 'light',
            'accent' => Sites::ACCENTS['purple'],
            'signedIn' => $user !== null,
            'mine' => $user !== null && $page['writer_type'] === 'user' && $page['writer_id'] === (string) $user->getKey(),
            'follows' => $user !== null && $this->followers->follows($user, $page['writer_type'], $page['writer_id']),
            'mailAvailable' => $page['public'] && $this->mail->available(),
            'notice' => (string) $request->session()->get('lpo_notice', ''),
            'problem' => (string) $request->session()->get('lpo_problem', ''),
            'csrf' => csrf_token(),
        ])->render();

        return response($html, 200, $this->headers($nonce) + [
            'Content-Type' => 'text/html; charset=UTF-8',
            // The page holds the session's form token and the reader's own follow state, so no shared cache keeps it.
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** One picture of an article, for a reader who may read the article. */
    public function file(Request $request, string $slug, string $file): Response
    {
        $row = $this->articles->readable($request->user(), $slug);
        $found = $row !== null && Str::isUuid($file) ? app(PostMedia::class)->find((string) $row->id, strtolower($file)) : null;
        $disk = Storage::disk(app(PostMedia::class)->disk());
        if ($found === null || (string) $found->kind !== 'picture' || ! $disk->exists((string) $found->path)) {
            return $this->sites->missing();
        }

        return $disk->response((string) $found->path, null, [
            'Content-Type' => (string) $found->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => (string) $row->scope === 'public' ? 'public, max-age=300' : 'private, no-store',
        ]);
    }

    /** A reader asks for new public articles of this writer by mail. */
    public function ask(Request $request, string $slug): RedirectResponse|Response
    {
        $row = $this->articles->readable($request->user(), $slug);
        if ($row === null) {
            return $this->sites->missing();
        }
        $email = $request->input('email');
        try {
            $this->mail->ask($request->user(), $row, is_string($email) ? $email : '');
            $request->session()->flash('lpo_notice', __('Thank you. If the address is right, a mail asks you to confirm it. No other mail comes before that.'));
        } catch (ArticleRefused $e) {
            $request->session()->flash('lpo_problem', $e->getMessage());
        }

        return redirect('/articles/'.$row->article_slug);
    }

    /** A signed-in reader follows the writer of this article, or stops following. */
    public function follow(Request $request, string $slug): RedirectResponse|Response
    {
        $row = $this->articles->readable($request->user(), $slug);
        if ($row === null) {
            return $this->sites->missing();
        }
        try {
            if ($request->input('follow') === '0') {
                $this->followers->unfollow($request->user(), (string) $row->writer_type, (string) $row->writer_id);
                $request->session()->flash('lpo_notice', __('You no longer follow this writer.'));
            } else {
                $this->followers->follow($request->user(), (string) $row->writer_type, (string) $row->writer_id);
                $request->session()->flash('lpo_notice', __('You follow this writer. Their new articles show on your articles page.'));
            }
        } catch (ArticleRefused $e) {
            $request->session()->flash('lpo_problem', $e->getMessage());
        }

        return redirect('/articles/'.$row->article_slug);
    }

    /** The page of the confirmation link. The address is confirmed only with the button, so a mail scanner that opens links confirms nothing. */
    public function confirmForm(Request $request, string $reader): Response
    {
        if (! $request->hasValidSignature()) {
            return $this->note(__('This link does not work'), __('The link is old or not complete. Ask for the mail again on the article page.'), 403);
        }

        return $this->note(__('Confirm your address'), __('Press the button to get new articles at this address. Every mail has a link that stops the mail.'), 200, $request->fullUrl());
    }

    public function confirm(Request $request, string $reader): Response
    {
        if (! $request->hasValidSignature()) {
            return $this->note(__('This link does not work'), __('The link is old or not complete. Ask for the mail again on the article page.'), 403);
        }

        return $this->mail->confirm($reader)
            ? $this->note(__('Your address is confirmed'), __('New articles from this writer now come to this address.'))
            : $this->note(__('This link does not work'), __('This address stopped the mail. Ask for the mail again on the article page.'), 410);
    }

    /** The link in every article mail. Opening it stops the mail at once. */
    public function stop(Request $request, string $reader): Response
    {
        if (! $request->hasValidSignature()) {
            return $this->note(__('This link does not work'), __('The link is not complete. Use the link in the mail as it is.'), 403);
        }
        $this->mail->stop($reader);

        return $this->note(__('The mail is stopped'), __('No more article mail from this writer comes to this address. The address was removed.'));
    }

    private function note(string $title, string $text, int $status = 200, ?string $action = null): Response
    {
        $nonce = base64_encode(random_bytes(16));
        $html = view('articles.note', [
            'title' => $title, 'text' => $text, 'action' => $action, 'csrf' => csrf_token(),
            'nonce' => $nonce, 'theme' => 'light', 'accent' => Sites::ACCENTS['purple'],
        ])->render();

        return response($html, $status, $this->headers($nonce) + ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    /** The headers of every article page: no script, pictures from this node only, forms to this node only. */
    private function headers(string $nonce): array
    {
        return [
            'Content-Security-Policy' => "default-src 'none'; script-src 'none'; img-src 'self'; style-src 'nonce-{$nonce}'; base-uri 'none'; form-action 'self'; frame-ancestors 'self'",
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
        ];
    }
}
