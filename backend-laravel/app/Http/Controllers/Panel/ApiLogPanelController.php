<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Services\Diagnostics\ApiLog;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** «لاگ درخواست‌ها»: the newest API requests, how they ended and why; errors only, or filtered by path. */
class ApiLogPanelController extends Controller
{
    public function index(Request $request): View
    {
        $errors = $request->boolean('errors', true);
        $path = (string) $request->query('path', '');
        $renewals = $request->boolean('renewals', false);

        return view('panel.logs', [
            'rows' => ApiLog::recent($errors, $path, 200, $renewals),
            'errorsOnly' => $errors,
            'renewals' => $renewals,
            'path' => $path,
            'mode' => strtolower((string) config('varagh.diagnostics.api_log', 'all')),
            'days' => (int) config('varagh.diagnostics.api_log_days', 14),
            'php' => ApiLog::phpLimits(),
        ]);
    }
}
