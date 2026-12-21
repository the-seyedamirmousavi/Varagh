<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Services\Analytics\ChurnAnalysis;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** «چرا رفتند؟»: the phones that went away, their last session and the probable cause. */
class ChurnPanelController extends Controller
{
    public function __construct(private readonly ChurnAnalysis $churn)
    {
    }

    public function index(Request $request): View
    {
        $days = in_array((int) $request->query('days', 30), [7, 14, 30, 90, 365], true) ? (int) $request->query('days', 30) : 30;
        $kind = in_array($request->query('kind'), ['REMOVED', 'LEFT'], true) ? $request->query('kind') : null;
        $cause = array_key_exists((string) $request->query('cause'), ChurnAnalysis::CAUSES) ? (string) $request->query('cause') : null;

        return view('panel.analytics-churn', [
            'r' => $this->churn->report($days, $kind, $cause), 'days' => $days, 'kind' => $kind, 'cause' => $cause, 'tab' => 'churn',
        ]);
    }
}
