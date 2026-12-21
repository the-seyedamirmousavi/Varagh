<?php

namespace App\Http\Controllers;

use App\Services\Activity\LeaderboardService;
use App\Support\CurrentInstall;
use App\Support\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** «پرمطالعه‌ترین‌ها»: who read the most this week, this month or ever. Open to everyone, with or without an account. */
class LeaderboardController extends Controller
{
    public function __construct(private readonly LeaderboardService $leaderboard)
    {
    }

    public function show(Request $request): JsonResponse
    {
        return response()->json($this->leaderboard->top((string) $request->query('period', 'week'), CurrentUser::id(), CurrentInstall::id()));
    }
}
