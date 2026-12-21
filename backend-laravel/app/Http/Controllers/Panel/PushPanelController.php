<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Services\Notifications\PushService;
use App\Support\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** «ارسال اعلان»: a notification to one phone, one reader or a group, and what became of the earlier ones. */
class PushPanelController extends Controller
{
    public function __construct(private readonly PushService $push)
    {
    }

    public function index(Request $request): View
    {
        return view('panel.push', [
            'audiences' => PushService::AUDIENCES,
            'sizes' => $this->push->audienceSizes(),
            'history' => $this->push->history(30),
            // "send to this phone" from a phone's page, "send to this reader" from a reader's page
            'preset' => [
                'audience' => $request->query('install') ? 'INSTALL' : ($request->query('user') ? 'USER' : 'ALL'),
                'detail' => (string) ($request->query('install') ?: $request->query('user') ?: ''),
            ],
        ]);
    }

    public function send(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:80'],
            'body' => ['required', 'string', 'max:400'],
            'audience' => ['required', Rule::in(array_keys(PushService::AUDIENCES))],
            'detail' => ['nullable', 'string', 'max:120'],
            'book_id' => ['nullable', 'uuid'],
            'days' => ['nullable', 'integer', 'min:1', 'max:30'],
        ], [
            'title.required' => 'عنوان اعلان را بنویسید.', 'body.required' => 'متن اعلان را بنویسید.',
            'title.max' => 'عنوان حداکثر ۸۰ نویسه است.', 'body.max' => 'متن حداکثر ۴۰۰ نویسه است.', 'book_id.uuid' => 'شناسهٔ کتاب درست نیست.',
        ]);
        $sent = $this->push->send(CurrentUser::requireId(), $data['title'], $data['body'], $data['book_id'] ?? null,
            $data['audience'], $data['detail'] ?? null, (int) ($data['days'] ?? 7));

        return redirect()->route('panel.push')->with('ok', 'اعلان برای '.\App\Support\Fa::num($sent['recipients']).' گوشی در صف رفت؛ هر گوشی در بررسی روزانه‌اش (حداکثر تا یک روز) آن را نشان می‌دهد.');
    }
}
