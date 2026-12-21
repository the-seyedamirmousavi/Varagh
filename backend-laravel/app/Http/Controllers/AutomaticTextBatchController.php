<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

/** Compatibility entry point for the automatic-live route registration. */
final class AutomaticTextBatchController
{
    public function __invoke(Request $request, StudioStageResultController $results)
    {
        return app(StudioTextBatchController::class)($request, $results);
    }
}
