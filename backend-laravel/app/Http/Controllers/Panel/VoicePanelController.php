<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\VoiceWork;
use App\Services\AuditService;
use App\Services\Voices\VoiceCommunityService;
use App\Support\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** «صداها»: creators' first gold recordings to review, what readers reported (decide: remove or keep), and the latest recordings. */
class VoicePanelController extends Controller
{
    public function __construct(private readonly VoiceCommunityService $community)
    {
    }

    public function index(): View
    {
        $works = VoiceWork::orderByDesc('created_at')->limit(60)->get();
        $pending = VoiceWork::where('gold_status', 'PENDING')->where('access', 'GOLD')->orderBy('updated_at')->get();

        return view('panel.voices', [
            'reports' => $this->community->openReports(),
            'works' => $works,
            'pendingGold' => $pending,
            'creators' => User::whereIn('id', $works->pluck('creator_id')->merge($pending->pluck('creator_id')))->get(['id', 'username', 'display_name'])->keyBy('id'),
            'totals' => [
                'published' => VoiceWork::where('status', 'PUBLISHED')->count(),
                'hidden' => VoiceWork::where('status', 'HIDDEN')->count(),
                'removed' => VoiceWork::where('status', 'REMOVED')->count(),
                'listeners' => (int) VoiceWork::sum('listeners'),
            ],
        ]);
    }

    public function decide(Request $request): RedirectResponse
    {
        $data = $request->validate(['targetType' => ['required', 'in:WORK,COMMENT'], 'targetId' => ['required', 'uuid'], 'uphold' => ['required', 'boolean']]);
        $this->community->decide(CurrentUser::requireId(), $data['targetType'], $data['targetId'], (bool) $data['uphold']);

        return back()->with('ok', $data['uphold'] ? 'حذف شد؛ گزارش‌ها تأیید شدند.' : 'گزارش‌ها رد شدند و دوباره دیده می‌شود.');
    }

    /** A creator's first gold recording: accepted (gold from now on, and their next ones need no review) or back to free. */
    public function gold(Request $request, string $id): RedirectResponse
    {
        $work = VoiceWork::where('id', $id)->where('gold_status', 'PENDING')->first();
        if ($work === null) {
            return back()->with('error', 'این صدا دیگر منتظر بررسی نیست.');
        }
        $accept = $request->boolean('accept');
        $work->update($accept ? ['gold_status' => 'APPROVED'] : ['gold_status' => null, 'access' => 'FREE']);
        app(AuditService::class)->admin(CurrentUser::requireId(), $accept ? 'VOICE_GOLD_APPROVED' : 'VOICE_GOLD_REJECTED', 'VoiceWork', $work->id, $work->title);

        return back()->with('ok', $accept ? 'طلایی شد؛ صداهای طلایی بعدی این سازنده بررسی لازم ندارند.' : 'رایگان ماند.');
    }
}
