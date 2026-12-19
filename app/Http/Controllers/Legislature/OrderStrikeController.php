<?php

namespace App\Http\Controllers\Legislature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Http\Controllers\Controller;
use App\Models\ExecutiveOrder;
use App\Models\Legislature;
use App\Services\Executive\OrderStrikeActs;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * POST /executive-orders/{order}/strike — a serving member of the legislature of the order's
 * place moves to strike the order (F-LEG-051; operator ruling 2026-12-19, rubric
 * `legislature-answers-order`). The engine decides who may file: this controller only finds the
 * legislature of the place and files the form. The filing opens a chamber vote and changes
 * nothing else.
 */
class OrderStrikeController extends Controller
{
    public function store(Request $request, ExecutiveOrder $order, ConstitutionalEngine $engine): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        $place = OrderStrikeActs::placeOf($order);
        $legislature = Legislature::ofPlace($place);

        $engine->file(OrderStrikeActs::FORM, $request->user(), [
            'legislature_id' => $legislature !== null ? (string) $legislature->id : null,
            'jurisdiction_id' => $place,
            'order_id' => (string) $order->id,
            'reason' => (string) $validated['reason'],
        ]);

        return back()->with('status', __('The motion to strike the order is filed. A chamber vote is open.'));
    }
}
