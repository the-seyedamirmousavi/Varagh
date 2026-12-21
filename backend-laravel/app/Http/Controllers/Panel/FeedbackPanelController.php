<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Services\Feedback\FeedbackService;
use App\Support\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** «نظرها و نظرسنجی»: when the app asks readers what they think, and what they said. */
class FeedbackPanelController extends Controller
{
    public function __construct(private readonly FeedbackService $feedback)
    {
    }

    public function index(Request $request): View
    {
        $category = array_key_exists((string) $request->query('category'), FeedbackService::CATEGORIES) ? (string) $request->query('category') : null;
        $rating = in_array((int) $request->query('rating'), [1, 2, 3, 4, 5], true) ? (int) $request->query('rating') : null;
        $unread = $request->boolean('unread');

        return view('panel.feedback', [
            'settings' => $this->feedback->settings(),
            'stats' => $this->feedback->stats(90),
            'result' => $this->feedback->list($category, $rating, $unread, max(0, (int) $request->query('page', 0))),
            'category' => $category, 'rating' => $rating, 'unread' => $unread,
        ]);
    }

    public function settings(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['nullable', Rule::in(['0', '1'])],
            'first_after_days' => ['required', 'integer', 'min:1', 'max:365'],
            'every_days' => ['required', 'integer', 'min:1', 'max:365'],
            'question' => ['nullable', 'string', 'max:120'],
        ]);
        $this->feedback->saveSettings(CurrentUser::requireId(), ($data['enabled'] ?? '0') === '1', (int) $data['first_after_days'],
            (int) $data['every_days'], (string) ($data['question'] ?? ''));

        return back()->with('ok', 'تنظیمات نظرسنجی ذخیره شد؛ گوشی‌ها در باز شدن بعدی اپ آن را می‌گیرند.');
    }

    public function read(): RedirectResponse
    {
        $n = $this->feedback->markAllRead();

        return back()->with('ok', \App\Support\Fa::num($n).' نظر خوانده‌شده علامت خورد.');
    }
}
