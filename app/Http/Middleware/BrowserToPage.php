<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * W-0568, operator order 2026-12-23 - a data address opened in a browser shows its page.
 *
 * Many pages read their data from an address of their own (the mail page reads
 * /connections/mailboxes). A person who opens such an address from a link, a bookmark or the
 * address bar saw a JSON object. This step looks at the answer: when a browser opened the address
 * as a page and the answer is plain JSON, it sends the browser to the page that shows that data.
 *
 * A page that fetches its data, a program with a key, and an Inertia visit are not changed: only
 * a browser that opens an address as a document sends the headers read in opensAPage().
 *
 * The page is the entry of PAGES, else the nearest address above it that is a page
 * (/node/reach/data goes to /node/reach). An address that is only for programs stays JSON
 * (PROGRAMS), and so does a file to keep (Content-Disposition) and a refusal.
 */
class BrowserToPage
{
    /** Data addresses whose page is not the address above them. */
    public const PAGES = [
        '/connections/mailboxes' => '/workspace/inbox',
        '/connections/scopes' => '/connections/services',
        '/connections/services/list' => '/connections/services',
        '/connections/phone' => '/connections/offer',
        '/node/links' => '/settings/sharing?part=links',
        '/node/connect' => '/settings/sharing?part=links',
        '/node/offers' => '/settings/sharing',
        '/node/choices' => '/node',
        '/node/guest-calls' => '/node',
        '/node/map-data' => '/node/bundles',
        '/drafts' => '/workspace',
        '/handoff/link' => '/workspace',
        '/people/card' => '/settings/relationships',
        '/frame/notices' => '/workspace',
        '/assistant-conversation' => '/workspace/jarvis',
        '/membership-offers' => '/organizations',
        '/message-translation/status' => '/messages',
        '/transcript-services' => '/connections/services',
        '/rooms/guests/panel' => '/civic/rooms',
        '/rooms/transcript/panel' => '/civic/rooms',
        '/rooms/transcript/captions' => '/civic/rooms',
        '/rooms/captions' => '/civic/rooms',
        '/rooms/meeting' => '/civic/rooms',
        '/display/box' => '/workspace/devices',
        '/settings/linked-shares' => '/settings/sharing',
        '/workspace/linked-shares' => '/settings/sharing',
        '/first-start/start-point' => '/first-start',
    ];

    /** Addresses for programs. They stay JSON for everyone. */
    public const PROGRAMS = ['/api', '/internal', '/.well-known', '/_matrix', '/dav', '/oauth', '/workspace/api', '/federation', '/dev', '/up',
        '/horizon', '/reach-check', '/tls-ask', '/guest-call', '/node/offers/wire', '/continue', '/signing'];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (! $response instanceof JsonResponse || $response->getStatusCode() !== 200 || ! self::opensAPage($request)
            || $response->headers->has('Content-Disposition')) {
            return $response;
        }
        $page = self::pageFor('/'.trim($request->path(), '/'));

        return $page === null ? $response : redirect($page);
    }

    /** A browser that opens an address as a document sends one of these headers. A fetch sends neither. */
    public static function opensAPage(Request $request): bool
    {
        if (! $request->isMethod('GET') || $request->headers->has('X-Inertia') || $request->ajax()) {
            return false;
        }

        return $request->headers->get('Sec-Fetch-Mode') === 'navigate'
            || ($request->headers->get('Sec-Fetch-Mode') === null && $request->headers->get('Upgrade-Insecure-Requests') === '1');
    }

    /** The page that shows the data of this address, or null when it has none. */
    public static function pageFor(string $path): ?string
    {
        foreach (self::PROGRAMS as $program) {
            if ($path === $program || str_starts_with($path, $program.'/')) {
                return null;
            }
        }
        for ($at = $path; $at !== '' && $at !== '/'; $at = substr($at, 0, (int) strrpos($at, '/'))) {
            if (isset(self::PAGES[$at])) {
                return self::PAGES[$at];
            }
            if ($at !== $path && self::isPage($at)) {
                return $at;
            }
        }

        return null;
    }

    /** Is there a GET address that answers with something other than plain data? */
    public static function isPage(string $path): bool
    {
        try {
            $route = app('router')->getRoutes()->match(Request::create($path, 'GET'));
            $action = $route->getActionName();
            if ($action === 'Closure' || $route->isFallback) {
                return $action === 'Closure' && ! $route->isFallback;
            }
            [$class, $method] = array_pad(explode('@', $action), 2, '__invoke');
            $type = method_exists($class, $method) ? (string) (new \ReflectionMethod($class, $method))->getReturnType() : '';

            return $type !== JsonResponse::class;
        } catch (\Throwable) {
            return false;
        }
    }
}
