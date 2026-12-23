<?php

namespace App\Services\Import;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Lane import-tools (W-0665). Calls one save method of the app's own store as the person, the way
 * the phone sync does (App\Services\Dav\DavWrites). So an imported note, contact, event or task
 * passes the same checks, gets the same row shape and writes the same change-feed row as one the
 * person saves on a page. The request is made here, in the process. Nothing goes over a network.
 */
final class StoreCall
{
    /**
     * Returns the answer of the method as an array, or one plain sentence when it refused.
     *
     * @param  array<string, mixed>  $data
     * @param  callable(Request): mixed  $method
     * @return array<string, mixed>|string
     */
    public static function as(User $user, array $data, callable $method): array|string
    {
        $request = Request::create('/import', 'POST', $data);
        $request->setUserResolver(fn () => $user);
        try {
            $answer = $method($request);
        } catch (ValidationException $e) {
            return (string) (collect($e->errors())->flatten()->first() ?? __('The store refused the item.'));
        } catch (HttpExceptionInterface $e) {
            return $e->getMessage() !== '' ? $e->getMessage() : __('The store refused the item.');
        }
        if ($answer instanceof JsonResponse) {
            $answer = $answer->getData(true);
        }

        return json_decode(json_encode($answer) ?: '[]', true) ?: [];
    }

    /** The id of the saved row in an answer of the shape {"data": {"id": ...}}, or null. */
    public static function idOf(array $answer): ?string
    {
        $id = $answer['data']['id'] ?? null;

        return is_string($id) && $id !== '' ? $id : null;
    }
}
