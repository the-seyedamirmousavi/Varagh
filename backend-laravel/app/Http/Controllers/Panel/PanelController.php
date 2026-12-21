<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\Controller;
use App\Models\Book;
use App\Models\Category;
use App\Models\Entitlement;
use App\Models\Order;
use App\Models\PremiumOrder;
use App\Models\PremiumSubscription;
use App\Models\User;
use App\Services\Admin\AdminBookService;
use App\Services\Admin\AdminMediaService;
use App\Services\Admin\AdminUserService;
use App\Services\Admin\BookImporter;
use App\Services\Analytics\AnalyticsInsights;
use App\Services\Analytics\AnalyticsReading;
use App\Services\Analytics\AnalyticsService;
use App\Services\Commerce\EntitlementService;
use App\Services\Commerce\OrderService;
use App\Services\Commerce\Payment\PaymentService;
use App\Services\Identity\UserLookup;
use App\Services\Media\ContentService;
use App\Services\PhoneNumbers;
use App\Services\Security\PasswordService;
use App\Support\ApiException;
use App\Support\CurrentUser;
use App\Support\Util;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The admin panel. Thin: every action delegates to the same services the admin API uses. */
class PanelController extends Controller
{
    public function __construct(
        private readonly AdminBookService $books,
        private readonly AdminMediaService $media,
        private readonly AdminUserService $users,
        private readonly BookImporter $importer,
        private readonly OrderService $orders,
        private readonly PaymentService $payments,
        private readonly EntitlementService $entitlements,
        private readonly AnalyticsService $analytics,
        private readonly AnalyticsInsights $insights,
    ) {
    }

    // ---------------------------------------------------------------- sign-in

    public function loginForm(Request $request): View|RedirectResponse
    {
        if ($request->session()->has('panel_admin_id') && ! $this->needsSetup()) {
            return redirect()->route('panel.dashboard');
        }

        return view('panel.login', ['setup' => $this->needsSetup(), 'hasDbPassword' => $this->databasePassword() !== '']);
    }

    /** True until the first administrator exists: the login page then offers to create one. */
    private function needsSetup(): bool
    {
        return ! User::where('roles', 'like', '%ADMIN%')->exists();
    }

    private function databasePassword(): string
    {
        return (string) config('database.connections.'.config('database.default').'.password');
    }

    /**
     * Creates the first administrator. Allowed only while there is none, and only for someone who knows the
     * database password (the one secret the owner of the hosting account has): a stranger who finds a fresh
     * install first cannot take it over.
     */
    public function setup(Request $request, PasswordService $passwords): RedirectResponse
    {
        if (! $this->needsSetup()) {
            return redirect()->route('panel.login');
        }
        $data = $request->validate([
            'email' => ['required', 'email', 'max:254'], 'password' => ['required', 'string', 'min:12', 'confirmed'],
            'db_password' => ['nullable', 'string'],
        ], ['password.min' => 'رمز مدیر دست‌کم ۱۲ نویسه باشد.', 'password.confirmed' => 'تکرار رمز با رمز یکی نیست.']);
        $dbPassword = $this->databasePassword();
        if ($dbPassword !== '' && ! hash_equals($dbPassword, (string) ($data['db_password'] ?? ''))) {
            Log::warning('Admin setup refused: wrong database password', ['ip' => $request->ip()]);

            return back()->withInput(['email' => $data['email']])->with('error', 'رمز پایگاه‌داده درست نیست.');
        }
        $username = 'admin';
        while (UserLookup::usernameExists($username)) {
            $username = 'admin_'.base_convert((string) random_int(1000, 99999), 10, 36);
        }
        $now = \Carbon\Carbon::now();
        $user = User::create([
            'email' => $data['email'], 'username' => $username, 'password_hash' => $passwords->hash($data['password']),
            'roles' => 'USER,ADMIN', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $request->session()->regenerate();
        $request->session()->put('panel_admin_id', $user->id);
        Log::info('First administrator created from the panel', ['user' => $user->id]);

        return redirect()->route('panel.dashboard')->with('ok', 'مدیر اول ساخته شد. از این به بعد با همین ایمیل و رمز وارد شوید.');
    }

    public function login(Request $request, PasswordService $passwords): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'string'], 'password' => ['required', 'string']]);
        $user = UserLookup::byEmail($data['email']);
        $matches = $passwords->matches($data['password'], $user?->password_hash);
        if ($user === null || ! $matches || ! $user->enabled || ! $user->isAdmin()) {
            return back()->withInput(['email' => $data['email']])->with('error', 'ایمیل یا رمز عبور درست نیست، یا این حساب مدیر نیست.');
        }
        $request->session()->regenerate();
        $request->session()->put('panel_admin_id', $user->id);
        Log::info('Admin panel sign-in', ['user' => $user->id]);

        return redirect()->route('panel.dashboard');
    }

    public function logout(Request $request): RedirectResponse
    {
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('panel.login');
    }

    // ---------------------------------------------------------------- dashboard

    public function dashboard(Request $request): string|\Symfony\Component\HttpFoundation\StreamedResponse
    {
        $days = in_array((int) $request->query('days', 14), [7, 14, 30, 90], true) ? (int) $request->query('days', 14) : 14;
        $readingPoints = \App\Services\Analytics\ReadingReturn::report($days);
        if ($request->query('export') === 'reading-csv') {
            return response()->streamDownload(static function () use ($readingPoints): void {
                $output = fopen('php://output', 'w');
                fputcsv($output, ['date', 'reading_installs', 'median_minutes', 'adjusted_median_minutes'], ',', '"', '');
                foreach ($readingPoints as $point) {
                    fputcsv($output, [$point['day'], $point['readers'], $point['actual'], $point['weighted']], ',', '"', '');
                }
                fclose($output);
            }, "reading-{$days}-days.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
        }
        $summary = $this->analytics->summary($days);
        $flow = $this->insights->flow(7);
        $week = Carbon::now('UTC')->subDays(7)->format('Y-m-d H:i:s.u');
        $catalog = fn () => Book::where('origin', 'CATALOG');

        $chartDays = array_column($readingPoints, 'day');
        $selectedDay = $request->query('readingDay');

        return view('panel.dashboard', [
            'readingNotes' => DB::table('reading_chart_notes')->whereIn('day', $chartDays)->pluck('body', 'day'),
            'selectedReadingDay' => in_array($selectedDay, $chartDays, true) ? $selectedDay : null,
            'counts' => [
                'books' => $catalog()->count(),
                'published' => $catalog()->where('status', 'PUBLISHED')->count(),
                'drafts' => $catalog()->where('status', 'DRAFT')->count(),
                'readers' => User::count(),
                'newReaders7d' => User::where('created_at', '>=', $week)->count(),
                'gold' => app(\App\Services\Commerce\PremiumService::class)->activeCount(),
                'voices' => DB::table('voice_works')->where('status', 'PUBLISHED')->count(),
                'voices7d' => DB::table('voice_works')->where('status', 'PUBLISHED')->where('published_at', '>=', $week)->count(),
            ],
            'attention' => [
                ['label' => 'پیش‌نویس‌هایی که هنوز فایل ندارند و منتشر نمی‌شوند', 'n' => $catalog()->where('status', 'DRAFT')->where('has_pdf', false)->where('audio_track_count', 0)->count(), 'url' => route('panel.books', ['status' => 'DRAFT'])],
                ['label' => 'کتاب‌های منتشرشده بدون جلد', 'n' => $catalog()->where('status', 'PUBLISHED')->where('has_cover', false)->count(), 'url' => route('panel.books', ['status' => 'PUBLISHED'])],
                ['label' => 'نظرهای گزارش‌شدهٔ کتاب‌ها', 'n' => app(\App\Services\Catalog\BookReviewService::class)->reportedCount(), 'url' => route('panel.reviews')],
                ['label' => 'گزارش‌های صداها که منتظر تصمیم شماست', 'n' => DB::table('content_reports')->where('status', 'OPEN')->count(), 'url' => route('panel.voices')],
                ['label' => 'درخواست‌های برداشت سازنده‌ها', 'n' => DB::table('payout_requests')->where('status', 'PENDING')->count(), 'url' => route('panel.accounting')],
                ['label' => 'حساب غیرفعال‌شده', 'n' => User::where('enabled', false)->count(), 'url' => route('panel.users')],
            ],
            'members' => app(\App\Services\Commerce\PremiumService::class)->subscriptions(6),
            'roadmap' => rescue(fn () => app(\App\Services\Roadmap\Roadmap::class)->state(), null, false),
            'summary' => $summary,
            'days' => $days,
            'interactions' => \App\Services\Analytics\InteractionReport::forDays($days),
            'readingReturn' => $readingPoints,
            'reading' => AnalyticsReading::report($days),
            'retention' => \App\Services\Analytics\Retention::report($days),
            'trend' => app(\App\Services\Analytics\DashboardInsights::class)->report($days),
            'churn' => rescue(fn () => app(\App\Services\Analytics\ChurnAnalysis::class)->report(max($days, 30)), null, false),
            'feedbackStats' => app(\App\Services\Feedback\FeedbackService::class)->stats(max($days, 30)),
            'feedbackNewest' => app(\App\Services\Feedback\FeedbackService::class)->list(null, null, false, 0, 4)['items'],
            'leaders' => array_slice(app(\App\Services\Activity\LeaderboardService::class)->top('week', null, null)['items'], 0, 6),
            'topScreens' => array_slice($flow['screens'], 0, 6),
            'tabs' => $flow['tabs'],
            'recentInstalls' => $this->insights->installs(null, 0, 6)['items'],
            'topBooks' => array_slice($summary['topBooks'], 0, 6),
            'topSearches' => array_slice($summary['topSearches'], 0, 6),
            'audit' => DB::table('audit_log')->orderByDesc('occurred_at')->limit(8)->get()->map(fn ($r) => [
                'at' => Carbon::parse($r->occurred_at, 'UTC')->getTimestampMs(), 'text' => \App\Support\AdminActions::describe($r->action, $r->details),
            ])->all(),
        ])->render();
    }

    // ---------------------------------------------------------------- books

    public function saveReadingChartNote(Request $request): RedirectResponse
    {
        $today = Carbon::today(AnalyticsReading::timezone());
        $data = $request->validate([
            'day' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$today->toDateString()],
            'body' => ['required', 'string', 'max:240'],
            'days' => ['required', Rule::in([7, 14, 30, 90])],
        ]);
        DB::table('reading_chart_notes')->upsert(
            [['day' => $data['day'], 'body' => $data['body']]],
            ['day'],
            ['body'],
        );

        return redirect()->route('panel.dashboard', ['days' => $data['days'], 'readingDay' => $data['day']])
            ->withFragment('reading-chart')->with('ok', 'یادداشت مطالعه ذخیره شد.');
    }

    public function books(Request $request): string
    {
        $page = (int) $request->query('page', 0);

        return \Illuminate\Support\Facades\Blade::render(require app_path('Views/Panel/BooksTemplate.php'), [
            'result' => $result = $this->books->list($request->query('q'), $request->query('status') ?: null, $page, 25),
            // minutes gold members spent this month on each book (reading and listening): its gold views
            'goldViews' => \Illuminate\Support\Facades\DB::table('listening_minutes')->where('target_type', 'BOOK')->where('paid', true)
                ->where('month', \App\Services\Accounting\AccountingService::monthOf(\Carbon\Carbon::now()))
                ->whereIn('target_id', array_column($result['items'], 'id'))->select('target_id', \Illuminate\Support\Facades\DB::raw('sum(ms) as ms'))
                ->groupBy('target_id')->pluck('ms', 'target_id')->map(fn ($ms) => intdiv((int) $ms, 60_000))->all(),
            'q' => (string) $request->query('q', ''),
            'status' => (string) $request->query('status', ''),
        ]);
    }

    public function access(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1'], 'ids.*' => ['uuid'],
            'access' => ['required', Rule::in(['FREE', 'GOLD'])],
        ], ['ids.required' => 'حداقل یک کتاب را انتخاب کنید.']);
        $changed = $this->books->setAccess(CurrentUser::requireId(), array_map('strtolower', $data['ids']), $data['access']);

        return back()->with('ok', count($changed).' کتاب '.($data['access'] === 'GOLD' ? 'فقط برای اعضای طلایی شد.' : 'برای همه رایگان شد.'));
    }

    public function createBook(): View
    {
        return view('panel.book', ['book' => null, 'categories' => $this->allCategories()]);
    }

    public function storeBook(Request $request): RedirectResponse
    {
        $book = $this->books->create(CurrentUser::requireId(), $this->bookData($request));
        $this->media->ensureCover(CurrentUser::requireId(), $book['id']); // a generated cover until a real one is uploaded

        return redirect()->route('panel.books.edit', $book['id'])->with('ok', 'کتاب به‌صورت پیش‌نویس ساخته شد. حالا فایل PDF و جلد را اضافه کنید.');
    }

    public function editBook(string $id): View
    {
        return view('panel.book', [
            'book' => $this->books->get($id), 'categories' => $this->allCategories(),
            'access' => $this->entitlements->listForBook(Util::uuid($id), 100),
        ]);
    }

    public function updateBook(Request $request, string $id): RedirectResponse
    {
        $this->books->update(CurrentUser::requireId(), $id, $this->bookData($request));

        return back()->with('ok', 'تغییرات ذخیره شد.');
    }

    public function bookStatus(string $id, string $action): RedirectResponse
    {
        $admin = CurrentUser::requireId();
        match ($action) {
            'publish' => $this->publishWithCover($admin, $id),
            'unpublish' => $this->books->unpublish($admin, $id),
            'archive' => $this->books->archive($admin, $id),
            default => throw ApiException::notFound('NOT_FOUND', 'Not found'),
        };

        return back()->with('ok', ['publish' => 'کتاب منتشر شد.', 'unpublish' => 'کتاب از فروشگاه برداشته شد (خریداران همچنان دسترسی دارند).', 'archive' => 'کتاب بایگانی شد.'][$action]);
    }

    /** Moves a book in the store order: to the very top, or one place up or down. */
    public function moveBook(string $id, string $direction): RedirectResponse
    {
        if (! in_array($direction, ['top', 'up', 'down'], true)) {
            abort(404);
        }
        $result = $this->books->move($id, $direction, CurrentUser::requireId());
        if (! $result['moved']) {
            return back()->with('ok', '«'.$result['title'].'» '.($direction === 'down' ? 'همین حالا آخرین کتاب است.' : 'همین حالا اولین کتاب است.'));
        }

        return back()->with('ok', '«'.$result['title'].'» به جایگاه '.$result['position'].' در فروشگاه رفت.');
    }

    private function publishWithCover(string $admin, string $id): array
    {
        $this->media->ensureCover($admin, $id);

        return $this->books->publish($admin, $id);
    }

    public function generateCover(string $id): RedirectResponse
    {
        $this->media->generateCover(CurrentUser::requireId(), $id, true);

        return back()->with('ok', 'یک جلد تصادفی ساخته شد. اگر خوشتان نیامد دوباره بزنید.');
    }

    public function deleteBook(string $id): RedirectResponse
    {
        $this->books->delete(CurrentUser::requireId(), $id);

        return redirect()->route('panel.books')->with('ok', 'کتاب حذف شد.');
    }

    /**
     * One piece of a file sent in pieces (see App\Support\ChunkedUploads): the raw body is the bytes,
     * the query says which piece of how many. Answers how many pieces the server has.
     */
    public function uploadChunk(Request $request): \Illuminate\Http\JsonResponse
    {
        $max = max((int) config('varagh.storage.max_pdf_bytes'), (int) config('varagh.storage.max_audio_bytes'));
        $body = $request->getContent(true); // a stream of the raw body, never read into memory as a whole
        try {
            $received = \App\Support\ChunkedUploads::append(
                (string) $request->query('token'), (int) $request->query('index'), (int) $request->query('total'),
                (string) $request->query('name'), $body, $max,
            );
        } finally {
            if (is_resource($body)) {
                fclose($body);
            }
        }

        return response()->json(['received' => $received]);
    }

    /** Installs the sample books (several languages, covers, audio) from resources/demo. */
    public function installDemo(\App\Services\Admin\DemoContentService $demo): RedirectResponse
    {
        @set_time_limit(300);
        ['books' => $added, 'posters' => $posters] = $demo->install(CurrentUser::requireId());

        return back()->with('ok', match (true) {
            $added > 0 => "{$added} کتاب نمونه اضافه و منتشر شد؛ حالا در اپ و سایت دیده می‌شوند.",
            $posters > 0 => "{$posters} پوستر بنر به کتاب‌های نمونه اضافه شد.",
            default => 'کتاب‌های نمونه از قبل نصب شده بودند.',
        });
    }

    public function removeDemo(\App\Services\Admin\DemoContentService $demo): RedirectResponse
    {
        $removed = $demo->remove(CurrentUser::requireId());

        return back()->with('ok', "{$removed} کتاب نمونه حذف شد.");
    }

    public function uploadPdf(Request $request, string $id): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file']], ['file.required' => 'یک فایل PDF انتخاب کنید.']);
        $this->media->uploadPdf(CurrentUser::requireId(), $id, $request->file('file'));

        return back()->with('ok', 'فایل PDF بارگذاری شد.');
    }

    public function removePdf(string $id): RedirectResponse
    {
        $this->media->removePdf(CurrentUser::requireId(), $id);

        return back()->with('ok', 'فایل PDF حذف شد.');
    }

    public function uploadEdition(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate(['file' => ['required', 'file'], 'language' => ['required', 'string', 'max:12'],
            'title' => ['nullable', 'string', 'max:300'], 'author' => ['nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:20000']], [
            'file.required' => 'فایل PDF این زبان را انتخاب کنید.', 'language.required' => 'زبان را انتخاب کنید.',
        ]);
        $language = (string) $request->input('language') === 'other' ? (string) $request->input('language_other') : (string) $request->input('language');
        $this->media->uploadEdition(CurrentUser::requireId(), $id, $language, $data['title'] ?? null, $request->file('file'), array_intersect_key($data, array_flip(['author', 'description'])));

        return back()->with('ok', 'نسخهٔ «'.\App\Support\Languages::name((string) \App\Support\Languages::normalize($language)).'» بارگذاری شد.');
    }

    public function removeEdition(string $id, string $language): RedirectResponse
    {
        $this->media->removeEdition(CurrentUser::requireId(), $id, $language);

        return back()->with('ok', 'نسخهٔ «'.\App\Support\Languages::name($language).'» حذف شد.');
    }

    public function uploadCover(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate(['file' => ['required', 'file'], 'language' => ['nullable', 'string', 'max:12']], ['file.required' => 'یک تصویر انتخاب کنید.']);
        $this->media->uploadCover(CurrentUser::requireId(), $id, $request->file('file'), $data['language'] ?? null);

        return back()->with('ok', 'جلد بارگذاری شد.');
    }

    public function uploadPoster(Request $request, string $id): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file'], 'language' => ['required', 'string', 'max:12']], [
            'file.required' => 'تصویر پوستر را انتخاب کنید.',
        ]);
        $this->media->uploadPoster(CurrentUser::requireId(), $id, (string) $request->input('language'), $request->file('file'));

        return back()->with('ok', 'پوستر «'.\App\Support\Languages::name((string) \App\Support\Languages::normalize((string) $request->input('language'))).'» بارگذاری شد.');
    }

    public function removePoster(string $id, string $language): RedirectResponse
    {
        $this->media->removePoster(CurrentUser::requireId(), $id, $language);

        return back()->with('ok', 'پوستر حذف شد.');
    }

    public function poster(string $id, string $language, ContentService $content): BinaryFileResponse
    {
        $f = $content->poster($id, $language, forAdmin: true);

        return new BinaryFileResponse($f['path'], 200, ['Content-Type' => $f['contentType'], 'Cache-Control' => 'private, max-age=60'], false, null, false, false);
    }

    public function cover(string $id, ContentService $content): BinaryFileResponse
    {
        $f = $content->coverForAdmin($id);

        return new BinaryFileResponse($f['path'], 200, ['Content-Type' => $f['contentType'], 'Cache-Control' => 'private, max-age=60'], false, null, false, false);
    }

    public function addTrack(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file'], 'title' => ['required', 'string', 'max:200'],
            'minutes' => ['nullable', 'numeric', 'min:0'], 'seconds' => ['nullable', 'numeric', 'min:0'],
            'chapters' => ['nullable', 'string'],
        ], ['file.required' => 'فایل صوتی را انتخاب کنید.']);
        $durationMs = (int) round((((float) ($data['minutes'] ?? 0)) * 60 + (float) ($data['seconds'] ?? 0)) * 1000);
        $this->media->addTrack(CurrentUser::requireId(), $id, $request->file('file'), $data['title'], $durationMs, null, $this->chapters($data['chapters'] ?? ''));

        return back()->with('ok', 'فایل صوتی اضافه شد.');
    }

    public function updateTrack(Request $request, string $id, string $trackId): RedirectResponse
    {
        $data = $request->validate(['title' => ['required', 'string', 'max:200'], 'chapters' => ['nullable', 'string']]);
        $this->media->updateTrack(CurrentUser::requireId(), $id, $trackId, ['title' => $data['title'], 'chapters' => $this->chapters($data['chapters'] ?? '')]);

        return back()->with('ok', 'بخش صوتی به‌روز شد.');
    }

    public function reorderTracks(Request $request, string $id): RedirectResponse
    {
        $positions = (array) $request->input('position', []);
        asort($positions);
        $this->media->reorderTracks(CurrentUser::requireId(), $id, array_map('strtolower', array_keys($positions)));

        return back()->with('ok', 'ترتیب بخش‌ها ذخیره شد.');
    }

    public function deleteTrack(string $id, string $trackId): RedirectResponse
    {
        $this->media->deleteTrack(CurrentUser::requireId(), $id, $trackId);

        return back()->with('ok', 'بخش صوتی حذف شد.');
    }

    // ---------------------------------------------------------------- automatic add

    public function importForm(): View
    {
        return view('panel.import', ['categories' => $this->allCategories(), 'results' => session('results')]);
    }

    public function import(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'files' => ['nullable', 'array', 'max:50'], 'files.*' => ['file'],
            'folder' => ['nullable', 'string', 'max:500'],
            'access' => ['nullable', Rule::in(['FREE', 'GOLD'])], 'publish' => ['nullable', 'boolean'],
            'author' => ['nullable', 'string', 'max:200'], 'categories' => ['nullable', 'array'], 'categories.*' => ['string', 'max:60'],
        ]);
        $options = [
            'access' => $data['access'] ?? 'FREE', 'publish' => $request->boolean('publish'),
            'author' => ($data['author'] ?? '') !== '' ? $data['author'] : null, 'categories' => $data['categories'] ?? [],
        ];
        $admin = CurrentUser::requireId();
        $results = [];
        foreach ((array) $request->file('files', []) as $file) {
            $results[] = ['file' => $file->getClientOriginalName()] + $this->importer->importFile($admin, $file->getRealPath(), $file->getClientOriginalName(), $options);
        }
        if (($data['folder'] ?? '') !== '') {
            $results = array_merge($results, $this->importer->importDirectory($admin, $data['folder'], $options));
        }
        if ($results === []) {
            return back()->with('error', 'فایل PDF انتخاب کنید یا مسیر یک پوشه را بنویسید.');
        }

        return redirect()->route('panel.import')->with('results', $results);
    }

    // ---------------------------------------------------------------- categories

    public function categories(): View
    {
        return view('panel.categories', [
            'categories' => Category::orderBy('sort_order')->orderBy('name_en')->get()
                ->map(fn (Category $c) => ['model' => $c, 'books' => DB::table('book_categories')->where('category_id', $c->id)->count()]),
        ]);
    }

    public function saveCategory(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'id' => ['nullable', 'uuid'], 'nameFa' => ['required', 'string', 'max:80'], 'nameEn' => ['nullable', 'string', 'max:80'],
            'sortOrder' => ['nullable', 'integer'],
        ], ['nameFa.required' => 'نام دسته را بنویسید.']);
        $data['sortOrder'] = isset($data['sortOrder']) ? (int) $data['sortOrder'] : null;
        $data['nameEn'] = trim((string) ($data['nameEn'] ?? '')) ?: $data['nameFa'];
        if (! empty($data['id'])) {
            // the app filters by the code, so an existing category keeps it
            $data['slug'] = Category::whereKey(strtolower($data['id']))->value('slug');
            $this->books->updateCategory(CurrentUser::requireId(), $data['id'], $data);
        } else {
            // the code the app uses is made from the English name: "Self help" -> "self-help" (a number when taken)
            $base = \Illuminate\Support\Str::slug($data['nameEn']) ?: 'category';
            $slug = $base;
            for ($i = 2; Category::where('slug', $slug)->exists(); $i++) {
                $slug = $base.'-'.$i;
            }
            $data['slug'] = substr($slug, 0, 60);
            $this->books->createCategory(CurrentUser::requireId(), $data);
        }

        return back()->with('ok', 'دسته ذخیره شد.');
    }

    public function deleteCategory(string $id): RedirectResponse
    {
        $this->books->deleteCategory(CurrentUser::requireId(), $id);

        return back()->with('ok', 'دسته حذف شد.');
    }

    // ---------------------------------------------------------------- orders, refunds, access

    public function premiumOrders(Request $request): View
    {
        $statuses = ['PENDING', 'PAID', 'FAILED', 'CANCELLED'];
        $status = $request->query('status');
        $status = in_array($status, $statuses, true) ? $status : null;

        $orders = PremiumOrder::query()->when($status, fn ($query) => $query->where('status', $status))
            ->orderByDesc('created_at')->orderByDesc('id')->paginate(25)->appends(['status' => $status]);

        return view('panel.premium-orders', [
            'orders' => $orders,
            'status' => $status,
            'statuses' => $statuses,
            'buyers' => User::whereIn('id', $orders->pluck('user_id')->filter()->unique())
                ->get(['id', 'username', 'display_name', 'email', 'phone'])->keyBy('id'),
            'subscriptions' => PremiumSubscription::whereIn('order_id', $orders->pluck('id'))->get()->keyBy('order_id'),
        ]);
    }

    public function orders(Request $request): View
    {
        $page = Util::clampPage((int) $request->query('page', 0));
        $status = (string) $request->query('status', '');
        $query = Order::orderByDesc('created_at');
        if ($status !== '') {
            $query->where('status', $status);
        }
        $total = (clone $query)->count();
        $rows = $query->forPage($page + 1, 25)->get();
        $emails = User::whereIn('id', $rows->pluck('user_id'))->get()->keyBy('id');

        return view('panel.orders', [
            'rows' => $rows->map(fn (Order $o) => $this->orders->view($o) + ['user' => $emails[$o->user_id]?->email ?? $emails[$o->user_id]?->username])->all(),
            'page' => $page, 'pages' => (int) ceil($total / 25), 'status' => $status,
            'books' => Book::where('origin', 'CATALOG')->orderBy('title')->get(['id', 'title']),
            'grants' => Entitlement::where('status', 'ACTIVE')->orderByDesc('granted_at')->limit(30)->get()->map(fn (Entitlement $e) => [
                'userId' => $e->user_id, 'bookId' => $e->book_id, 'source' => $e->source, 'at' => Util::ms($e->granted_at),
                'user' => User::whereKey($e->user_id)->value('email') ?? User::whereKey($e->user_id)->value('username'),
                'title' => Book::whereKey($e->book_id)->value('title'),
            ])->all(),
        ]);
    }

    public function refund(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:200']]);
        $this->payments->refund(CurrentUser::requireId(), $id, $data['reason'] ?? null);

        return back()->with('ok', 'بازپرداخت ثبت شد و دسترسی کاربر برداشته شد. پول را در پنل درگاه برگردانید.');
    }

    public function grant(Request $request): RedirectResponse
    {
        $data = $request->validate(['who' => ['required', 'string', 'max:254'], 'bookId' => ['required', 'uuid']],
            ['who.required' => 'شمارهٔ همراه، ایمیل یا نام کاربری را بنویسید.']);
        $user = UserLookup::find($data['who'])
            ?? throw ApiException::notFound('USER_NOT_FOUND', 'کسی با این شماره، ایمیل یا نام کاربری پیدا نشد؛ اگر هنوز وارد اپ نشده، اول یک بار وارد شود.');
        $this->entitlements->assertNotBlocked($user->id, strtolower($data['bookId']));
        $this->entitlements->grant($user->id, strtolower($data['bookId']), null, 'ADMIN_GRANT');

        return back()->with('ok', 'کتاب به کاربر داده شد.');
    }

    public function revoke(string $userId, string $bookId): RedirectResponse
    {
        $this->entitlements->revoke(Util::uuid($userId), Util::uuid($bookId), 'admin');

        return back()->with('ok', 'دسترسی برداشته شد.');
    }

    // ---------------------------------------------------------------- readers

    public function createAiProfile(Request $request): RedirectResponse
    {
        $profile = app(\App\Services\Identity\AiProfiles::class)->create(CurrentUser::requireId(), $request->all());
        return redirect()->route('panel.users.show', $profile->id)->with('ok', 'نمایهٔ هوش مصنوعی ساخته شد.');
    }

    public function users(Request $request): string
    {
        $result = $this->users->list($request->query('q'), (int) $request->query('page', 0), 25);
        $data = ['result' => $result, 'q' => (string) $request->query('q', ''), 'me' => CurrentUser::requireId()];

        if (! \Illuminate\Support\Facades\Route::has('panel.users.ai')) {
            return view('panel.users', $data)->render();
        }

        return \Illuminate\Support\Facades\Blade::render(<<<'BLADE'
@extends('panel.users')
@section('content')
<details class="card">
    <summary>ساخت نمایهٔ هوش مصنوعی</summary>
    <form method="post" action="{{ route('panel.users.ai') }}">@csrf
        <p class="muted">نمایه با برچسب AI و تاریخ واقعی ایجاد حساب نمایش داده می‌شود.</p>
        <label>نام کاربری <input name="username" required maxlength="20" dir="ltr" value="{{ old('username') }}"></label>
        <label>نام نمایشی <input name="name" required maxlength="40" value="{{ old('name') }}"></label>
        <label>معرفی <textarea name="bio" maxlength="400">{{ old('bio') }}</textarea></label>
        <button class="btn" type="submit">ساخت نمایه</button>
    </form>
</details>
@parent
@endsection
BLADE, $data, deleteCachedView: true);
    }

    /** One reader: account, every book they have, and the buttons to close or reopen access. */
    public function showUser(string $id): View
    {
        $user = User::find(Util::uuid($id)) ?? throw ApiException::notFound('USER_NOT_FOUND', 'کاربر پیدا نشد.');

        $events = DB::table('analytics_events')->where('user_id', $user->id)
            ->orderByDesc('client_time')->orderByDesc('id')->simplePaginate(40, ['name', 'screen', 'props', 'client_time'], 'events');
        $listening = DB::table('voice_listens as l')->join('voice_works as w', 'w.id', '=', 'l.work_id')
            ->where('l.user_id', $user->id)->groupBy('w.category')->selectRaw('w.category, sum(l.listened_ms) as duration_ms')
            ->orderByDesc('duration_ms')->get();
        return view('panel.user', [
            'events' => $events, 'listening' => $listening, 'phone' => $user->phone,
            'readTitles' => DB::table('analytics_events')->where('user_id', $user->id)->where('name', 'reading_session')
                ->whereNotNull('props->title')->select('props->title as title')->selectRaw('count(*) as sessions')
                ->groupBy('props->title')->orderByDesc('sessions')->limit(10)->get(),
            'lastActivity' => DB::table('analytics_events')->where('user_id', $user->id)->max('client_time'),
            'profile' => app(\App\Services\Identity\UserService::class)->toProfile($user),
            'u' => $this->users->view($user),
            'gold' => app(\App\Services\Commerce\PremiumService::class)->status(null, $user->id),
            'memberships' => app(\App\Services\Commerce\PremiumService::class)->subscriptions(20, true, $user->id),
            'rows' => $this->entitlements->listForUser($user->id),
            'books' => Book::where('origin', 'CATALOG')->where('status', '!=', 'ARCHIVED')->orderBy('title')->get(['id', 'title', 'access']),
            'me' => CurrentUser::requireId(),
        ]);
    }

    public function blockAccess(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate(['bookId' => ['required', 'uuid'], 'reason' => ['nullable', 'string', 'max:200']]);
        $this->entitlements->block(CurrentUser::requireId(), Util::uuid($id), strtolower($data['bookId']), $data['reason'] ?? null);

        return back()->with('ok', 'دسترسی کاربر به این کتاب بسته شد. تا زمانی که دوباره بازش نکنید نه می‌خواند، نه می‌تواند دوباره بخرد یا بگیرد.');
    }

    /** Takes the book away but lets the reader buy it again (unlike a block, which also stops buying). */
    public function revokeAccess(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate(['bookId' => ['required', 'uuid'], 'reason' => ['nullable', 'string', 'max:200']]);
        $this->entitlements->revoke(Util::uuid($id), strtolower($data['bookId']), ($data['reason'] ?? '') !== '' ? $data['reason'] : 'admin');

        return back()->with('ok', 'دسترسی کاربر لغو شد؛ برای داشتن دوباره‌اش باید دوباره بخرد.');
    }

    public function unblockAccess(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate(['bookId' => ['required', 'uuid']]);
        $this->entitlements->unblock(CurrentUser::requireId(), Util::uuid($id), strtolower($data['bookId']));

        return back()->with('ok', 'بسته‌بودن دسترسی برداشته شد.');
    }

    public function grantAccess(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate(['bookId' => ['required', 'uuid']]);
        $this->entitlements->assertNotBlocked(Util::uuid($id), strtolower($data['bookId']));
        $this->entitlements->grant(Util::uuid($id), strtolower($data['bookId']), null, 'ADMIN_GRANT');

        return back()->with('ok', 'کتاب به کاربر داده شد.');
    }

    public function updateUser(Request $request, string $id): RedirectResponse
    {
        $admin = CurrentUser::requireId();
        $id = Util::uuid($id);
        if ($request->has('enabled')) {
            $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
            $this->users->setEnabled($admin, $id, $request->boolean('enabled'), $data['reason'] ?? null);
        }
        if ($request->has('admin')) {
            $this->users->setAdmin($admin, $id, $request->boolean('admin'));
        }

        return back()->with('ok', 'حساب به‌روز شد.');
    }

    // ---------------------------------------------------------------- analytics

    public function analytics(Request $request): View
    {
        $days = (int) $request->query('days', 30);

        $summary = $this->analytics->summary($days);
        $now = Carbon::now('UTC');
        $campaigns = DB::table('campaign_events')->where('started_at', '>=', $summary['daily'][0]['day'])
            ->where('started_at', '<=', $now)->orderBy('started_at')->orderBy('id')->get();
        foreach ($campaigns as $campaign) {
            $start = Carbon::parse($campaign->started_at, 'UTC');
            $seconds = min(7 * 86400, max(0, $now->timestamp - $start->timestamp));
            $count = fn ($a, $b) => DB::table('analytics_installs')->where('first_seen_at', '>=', $a)->where('first_seen_at', '<', $b)->count();
            $campaign->before = $count($start->copy()->subSeconds($seconds), $start);
            $campaign->after = $count($start, $start->copy()->addSeconds($seconds));
            $campaign->hours = round($seconds / 3600, 1);
        }
        $markers = $campaigns->groupBy(fn ($row) => substr($row->started_at, 0, 10));
        return view('panel.analytics', ['s' => $summary, 'campaigns' => $campaigns, 'markers' => $markers,
            'days' => min(max($days, 1), 365), 'tab' => 'overview']);
    }

    public function addCampaign(Request $request): RedirectResponse
    {
        $data = $request->validate(['title' => ['required', 'string', 'max:120'], 'start' => ['nullable', 'date_format:Y-m-d\TH:i']]);
        $start = empty($data['start']) ? Carbon::now('UTC') : Carbon::createFromFormat('!Y-m-d\TH:i', $data['start'], 'Asia/Tehran')->utc();
        if ($start->isFuture()) {
            return back()->withErrors(['start' => 'زمان شروع باید اکنون یا در گذشته باشد.'])->withInput();
        }
        DB::table('campaign_events')->insert(['title' => $data['title'], 'started_at' => $start]);
        return back()->with('ok', 'رویداد روی نمودار ثبت شد.');
    }

    /** Screen-by-screen behaviour: visits, time on screen, tab taps, how readers move, how often one reader returns to a screen. */
    public function analyticsScreens(Request $request): View
    {
        $days = (int) $request->query('days', 30);

        return view('panel.analytics-screens', ['f' => $this->insights->flow($days), 'days' => min(max($days, 1), 365), 'tab' => 'screens']);
    }

    /** How long readers read, per day and per device. */
    public function analyticsReading(Request $request): View
    {
        $days = (int) $request->query('days', 30);

        return view('panel.analytics-reading', ['r' => AnalyticsReading::report($days), 'days' => min(max($days, 1), 365), 'tab' => 'reading']);
    }

    public function analyticsReadingExport(): StreamedResponse
    {
        return app(AnalyticsController::class)->readingExport();
    }

    public function analyticsInstalls(Request $request): View
    {
        $q = (string) $request->query('q', '');

        return view('panel.analytics-installs', ['result' => $this->insights->installs($q, (int) $request->query('page', 0), 25), 'q' => $q, 'tab' => 'installs']);
    }

    public function analyticsInstall(string $installId): View
    {
        return view('panel.analytics-install', [
            'd' => $this->insights->installDetail($installId), 'tab' => 'installs',
            'reading' => AnalyticsReading::report(60, $installId),
        ]);
    }

    public function analyticsEvents(Request $request): View
    {
        $filter = ['installId' => $request->query('installId') ?: null, 'name' => $request->query('name') ?: null];
        $page = Util::clampPage((int) $request->query('page', 0));
        $rows = $this->analytics->events($filter, $page, 100);

        return view('panel.analytics-events', [
            'rows' => $rows, 'page' => $page, 'filter' => $filter, 'tab' => 'events',
            'names' => DB::table('analytics_events')->distinct()->orderBy('name')->pluck('name')->all(),
        ]);
    }

    public function analyticsExport(Request $request): StreamedResponse
    {
        return app(AnalyticsController::class)->export($request);
    }

    // ---------------------------------------------------------------- helpers

    private function allCategories()
    {
        return Category::orderBy('sort_order')->orderBy('name_en')->get();
    }

    /** "۱۲۰٬۰۰۰", "120,000" and "120000" all mean 120000. */
    private function number(string $value): int
    {
        return (int) preg_replace('/\D/', '', (string) PhoneNumbers::asciiDigits($value));
    }

    private function bookData(Request $request): array
    {
        $request->validate([
            'title' => ['required', 'string', 'max:300'], 'author' => ['nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:20000'], 'language' => ['nullable', 'string', 'regex:/^[a-z]{2,3}$/'],
            'pageCount' => ['nullable', 'integer', 'min:1'], 'access' => ['nullable', Rule::in(['FREE', 'GOLD'])],
            'categories' => ['nullable', 'array', 'max:20'], 'categories.*' => ['string', 'max:60'],
            'tags' => ['nullable', 'string', 'max:500'],
        ], ['title.required' => 'عنوان کتاب را بنویسید.']);
        $tags = array_values(array_filter(array_map('trim', explode(',', str_replace('،', ',', (string) $request->input('tags', ''))))));

        return [
            'title' => trim((string) $request->input('title')),
            'author' => $request->input('author'), 'description' => $request->input('description'),
            'language' => $request->input('language') ?: null, 'pageCount' => $request->input('pageCount') ?: null,
            'access' => $request->input('access', 'FREE'),
            'categories' => (array) $request->input('categories', []), 'tags' => $tags,
            'featured' => $request->boolean('featured'),
            'audiobookEnabled' => $request->has('audiobook_present') ? $request->boolean('audiobookEnabled') : null,
        ];
    }

    /** One chapter per line: "mm:ss  title" or "seconds  title". */
    private function chapters(string $text): array
    {
        $out = [];
        foreach (preg_split('/\R/u', trim($text)) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (! preg_match('/^(\d+):(\d{1,2})(?::(\d{1,2}))?\s+(.+)$/u', $line, $m) && ! preg_match('/^(\d+)()()\s+(.+)$/u', $line, $m)) {
                throw ApiException::invalid('INVALID_CHAPTER', "سطر فصل درست نیست: «{$line}» (مثال: 03:25 عنوان فصل)");
            }
            $seconds = $m[3] !== '' ? ((int) $m[1] * 3600 + (int) $m[2] * 60 + (int) $m[3]) : ($m[2] !== '' ? (int) $m[1] * 60 + (int) $m[2] : (int) $m[1]);
            $out[] = ['title' => $m[4], 'startMs' => $seconds * 1000];
        }

        return $out;
    }
}
