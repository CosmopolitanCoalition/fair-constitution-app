<?php

namespace App\Http\Controllers;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The fallback route of the web group (polish lane two). An address no route answers runs inside
 * the web middleware here, so the session, the signed-in person and the shared page props are
 * known. It answers 404; the exception renderer in bootstrap/app.php draws the Error page: in the
 * frame for a signed-in person, a plain page for a guest.
 */
class MissingPageController extends Controller
{
    public function __invoke(): never
    {
        throw new NotFoundHttpException;
    }
}
