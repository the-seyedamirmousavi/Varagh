<?php

namespace App\Http\Controllers;

use App\Services\Notifications\PushService;
use App\Support\ApiException;
use App\Support\CurrentInstall;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The app's daily check-in: the notifications sent to this phone from the panel (see PushService). */
class InboxController extends Controller
{
    public function __construct(private readonly PushService $push)
    {
    }

    /** ?deliver=0: only the check-in (notifications are switched off on the phone; the messages wait). */
    public function inbox(Request $request): JsonResponse
    {
        return response()->json(['messages' => $this->push->inbox($this->install(), $request->query('deliver') !== '0')]);
    }

    public function opened(string $id): Response
    {
        $this->push->opened($this->install(), $id);

        return response()->noContent();
    }

    private function install(): string
    {
        return CurrentInstall::id() ?? throw ApiException::badRequest('INSTALL_ID_REQUIRED', 'X-Install-Id header is required');
    }
}
