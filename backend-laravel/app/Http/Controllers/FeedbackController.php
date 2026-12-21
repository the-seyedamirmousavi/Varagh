<?php

namespace App\Http\Controllers;

use App\Services\Feedback\FeedbackService;
use App\Support\CurrentInstall;
use App\Support\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** A reader's opinion from the app: the periodic survey, or Settings ‹ send feedback ›. With or without an account. */
class FeedbackController extends Controller
{
    public function __construct(private readonly FeedbackService $feedback)
    {
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'rating' => ['nullable', 'integer', 'min:1', 'max:5'],
            'category' => ['nullable', 'string', 'max:16'],
            'message' => ['nullable', 'string', 'max:2000'],
            'trigger' => ['nullable', 'string', 'max:16'],
            'appVersion' => ['nullable', 'string', 'max:32'],
            'screen' => ['nullable', 'string', 'max:48'],
        ]);
        $id = $this->feedback->submit(CurrentInstall::id(), CurrentUser::id(), isset($data['rating']) ? (int) $data['rating'] : null,
            $data['category'] ?? null, $data['message'] ?? null, (string) ($data['trigger'] ?? 'settings'), $data['appVersion'] ?? null, $data['screen'] ?? null);

        return response()->json(['id' => $id], 201);
    }
}
