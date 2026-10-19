<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\Controller;
use App\Models\Book;
use App\Models\Category;
use App\Models\Entitlement;
use App\Models\Order;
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

    public function dashboard(): View
    {
        $summary = $this->analytics->summary(14);
        $flow = $this->insights->flow(7);
        $week = Carbon::now('UTC')->subDays(7)->format('Y-m-d H:i:s.u');
        $paid = fn () => DB::table('orders')->where('status', 'PAID')->where('amount', '>', 0);
        $catalog = fn () => Book::where('origin', 'CATALOG');

        return view('panel.dashboard', [
            'counts' => [
                'books' => $catalog()->count(),
                'published' => $catalog()->where('status', 'PUBLISHED')->count(),
                'drafts' => $catalog()->where('status', 'DRAFT')->count(),
                'readers' => User::count(),
                'newReaders7d' => User::where('created_at', '>=', $week)->count(),
                'paidOrders' => $paid()->count(),
                'revenue' => (int) $paid()->sum('amount'),
                'paidOrders7d' => $paid()->where('paid_at', '>=', $week)->count(),
                'revenue7d' => (int) $paid()->where('paid_at', '>=', $week)->sum('amount'),
            ],
            'attention' => [
                ['label' => 'پیش‌نویس‌هایی که هنوز فایل ندارند و منتشر نمی‌شوند', 'n' => $catalog()->where('status', 'DRAFT')->where('has_pdf', false)->where('audio_track_count', 0)->count(), 'url' => route('panel.books', ['status' => 'DRAFT'])],
                ['label' => 'کتاب‌های منتشرشده بدون جلد', 'n' => $catalog()->where('status', 'PUBLISHED')->where('has_cover', false)->count(), 'url' => route('panel.books', ['status' => 'PUBLISHED'])],
                ['label' => 'سفارش‌های در انتظار پرداخت', 'n' => Order::where('status', 'PENDING')->count(), 'url' => route('panel.orders', ['status' => 'PENDING'])],
                ['label' => 'پرداخت ناموفق در ۷ روز اخیر', 'n' => Order::where('status', 'FAILED')->where('created_at', '>=', $week)->count(), 'url' => route('panel.orders', ['status' => 'FAILED'])],
                ['label' => 'حساب غیرفعال‌شده', 'n' => User::where('enabled', false)->count(), 'url' => route('panel.users')],
            ],
            'orders' => Order::orderByDesc('created_at')->limit(6)->get()->map(fn (Order $o) => $this->orders->view($o))->all(),
            'summary' => $summary,
            'reading' => AnalyticsReading::report(14),
            'topScreens' => array_slice($flow['screens'], 0, 6),
            'tabs' => $flow['tabs'],
            'recentInstalls' => $this->insights->installs(null, 0, 6)['items'],
            'topBooks' => array_slice($summary['topBooks'], 0, 6),
            'topSearches' => array_slice($summary['topSearches'], 0, 6),
            'audit' => DB::table('audit_log')->orderByDesc('occurred_at')->limit(8)->get()->map(fn ($r) => [
                'at' => Carbon::parse($r->occurred_at, 'UTC')->getTimestampMs(), 'action' => $r->action, 'entity' => $r->entity_type, 'details' => $r->details,
            ])->all(),
        ]);
    }

    // ---------------------------------------------------------------- books

    public function books(Request $request): View
    {
        $page = (int) $request->query('page', 0);

        return view('panel.books', [
            'result' => $this->books->list($request->query('q'), $request->query('status') ?: null, $page, 25),
            'q' => (string) $request->query('q', ''),
            'status' => (string) $request->query('status', ''),
        ]);
    }

    public function prices(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1'], 'ids.*' => ['uuid'],
            'mode' => ['required', Rule::in(['SET', 'FREE', 'PERCENT'])],
            'amount' => ['nullable', 'string'], 'percent' => ['nullable', 'numeric'],
        ], ['ids.required' => 'حداقل یک کتاب را انتخاب کنید.']);
        $changed = $this->books->setPrices(CurrentUser::requireId(), array_map('strtolower', $data['ids']), $data['mode'],
            isset($data['amount']) && $data['amount'] !== '' ? $this->number($data['amount']) : null,
            isset($data['percent']) ? (float) $data['percent'] : null, null);

        return back()->with('ok', 'قیمت '.count($changed).' کتاب به‌روز شد.');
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

    public function uploadCover(Request $request, string $id): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file']], ['file.required' => 'یک تصویر انتخاب کنید.']);
        $this->media->uploadCover(CurrentUser::requireId(), $id, $request->file('file'));

        return back()->with('ok', 'جلد بارگذاری شد.');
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
            'price' => ['nullable', 'string'], 'publish' => ['nullable', 'boolean'],
            'author' => ['nullable', 'string', 'max:200'], 'categories' => ['nullable', 'array'], 'categories.*' => ['string', 'max:60'],
        ]);
        $options = [
            'price' => isset($data['price']) ? $this->number($data['price']) : 0, 'publish' => $request->boolean('publish'),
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
            'id' => ['nullable', 'uuid'], 'slug' => ['required', 'string', 'regex:/^[a-z0-9-]{1,60}$/'],
            'nameFa' => ['required', 'string', 'max:80'], 'nameEn' => ['required', 'string', 'max:80'], 'sortOrder' => ['nullable', 'integer'],
        ], ['slug.regex' => 'شناسه فقط حروف کوچک انگلیسی، عدد و خط تیره دارد.']);
        $data['sortOrder'] = isset($data['sortOrder']) ? (int) $data['sortOrder'] : null;
        if (! empty($data['id'])) {
            $this->books->updateCategory(CurrentUser::requireId(), $data['id'], $data);
        } else {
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
        $data = $request->validate(['email' => ['required', 'string'], 'bookId' => ['required', 'uuid']]);
        $user = UserLookup::byEmail($data['email']) ?? throw ApiException::notFound('USER_NOT_FOUND', 'کاربری با این ایمیل پیدا نشد.');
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

    public function users(Request $request): View
    {
        $result = $this->users->list($request->query('q'), (int) $request->query('page', 0), 25);

        return view('panel.users', ['result' => $result, 'q' => (string) $request->query('q', ''), 'me' => CurrentUser::requireId()]);
    }

    /** One reader: account, every book they have, and the buttons to close or reopen access. */
    public function showUser(string $id): View
    {
        $user = User::find(Util::uuid($id)) ?? throw ApiException::notFound('USER_NOT_FOUND', 'کاربر پیدا نشد.');

        return view('panel.user', [
            'u' => $this->users->view($user),
            'rows' => $this->entitlements->listForUser($user->id),
            'books' => Book::where('origin', 'CATALOG')->where('status', '!=', 'ARCHIVED')->orderBy('title')->get(['id', 'title', 'price_amount']),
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
            $this->users->setEnabled($admin, $id, $request->boolean('enabled'));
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

        return view('panel.analytics', ['s' => $this->analytics->summary($days), 'days' => min(max($days, 1), 365), 'tab' => 'overview']);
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
            'pageCount' => ['nullable', 'integer', 'min:1'], 'priceAmount' => ['nullable', 'string', 'max:20'],
            'priceCurrency' => ['nullable', 'string', 'regex:/^[A-Z]{3}$/'],
            'categories' => ['nullable', 'array', 'max:20'], 'categories.*' => ['string', 'max:60'],
            'tags' => ['nullable', 'string', 'max:500'],
        ], ['title.required' => 'عنوان کتاب را بنویسید.']);
        $tags = array_values(array_filter(array_map('trim', explode(',', str_replace('،', ',', (string) $request->input('tags', ''))))));

        return [
            'title' => trim((string) $request->input('title')),
            'author' => $request->input('author'), 'description' => $request->input('description'),
            'language' => $request->input('language') ?: null, 'pageCount' => $request->input('pageCount') ?: null,
            'priceAmount' => $this->number((string) $request->input('priceAmount', '0')),
            'priceCurrency' => $request->input('priceCurrency') ?: null,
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
