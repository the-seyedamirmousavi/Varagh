<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Models\Book;
use App\Models\Category;
use App\Services\Commerce\DiscountService;
use App\Support\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Discounts in the admin panel: list, the full form (with a preview), switching on/off, usage. */
class DiscountPanelController extends Controller
{
    public function __construct(private readonly DiscountService $discounts)
    {
    }

    public function index(): View
    {
        return view('panel.discounts', ['rows' => $this->discounts->list()]);
    }

    public function create(Request $request): View
    {
        return $this->form(null, $request->old() ?: ['percent' => 100, 'scope' => 'all', 'audience' => 'everyone', 'active' => true]);
    }

    public function edit(string $id): View
    {
        $d = $this->discounts->view($this->discounts->find($id));

        return $this->form($d, $this->toForm($d) + (session()->getOldInput() ?: []), $this->discounts->uses($id, 50));
    }

    public function store(Request $request): RedirectResponse
    {
        $d = $this->discounts->create(CurrentUser::requireId(), $this->spec($request), 'PANEL');

        return redirect()->route('panel.discounts.edit', $d->id)->with('ok', 'تخفیف ساخته شد: '.$this->discounts->view($d)['summary']);
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $this->discounts->update(CurrentUser::requireId(), $id, $this->spec($request));

        return back()->with('ok', 'تغییرات ذخیره شد.');
    }

    /** Shows what the form would create, without saving it. */
    public function preview(Request $request): View
    {
        $in = $this->spec($request);
        $id = $request->input('id');
        $existing = is_string($id) && $id !== '' ? $this->discounts->view($this->discounts->find($id)) : null;

        return $this->form($existing, $request->all(), $existing ? $this->discounts->uses($existing['id'], 50) : [], $this->discounts->preview($in));
    }

    public function toggle(string $id): RedirectResponse
    {
        $d = $this->discounts->find($id);
        $this->discounts->setActive(CurrentUser::requireId(), $id, ! $d->active);

        return back()->with('ok', $d->active ? 'تخفیف خاموش شد.' : 'تخفیف روشن شد.');
    }

    public function delete(string $id): RedirectResponse
    {
        $this->discounts->delete(CurrentUser::requireId(), $id);

        return redirect()->route('panel.discounts')->with('ok', 'تخفیف حذف شد.');
    }

    private function form(?array $discount, array $values, array $uses = [], ?array $preview = null): View
    {
        return view('panel.discount', [
            'd' => $discount, 'v' => $values, 'uses' => $uses, 'preview' => $preview,
            'categories' => Category::orderBy('sort_order')->orderBy('slug')->get(),
            'books' => Book::where('origin', 'CATALOG')->where('price_amount', '>', 0)->orderBy('title')->get(['id', 'title', 'price_amount']),
        ]);
    }

    /** The form's fields, in the names DiscountService::normalize() reads. */
    private function spec(Request $request): array
    {
        $num = fn (string $k) => ($v = trim((string) $request->input($k, ''))) === '' ? null : $v;

        return [
            'name' => (string) $request->input('name', ''), 'occasion' => (string) $request->input('occasion', ''),
            'description' => (string) $request->input('description', ''), 'percent' => $num('percent'),
            'scope' => (string) $request->input('scope', 'all'), 'categories' => (array) $request->input('categories', []),
            'bookIds' => (array) $request->input('bookIds', []), 'audience' => (string) $request->input('audience', 'everyone'),
            'firstInstalls' => $num('firstInstalls'), 'installWindowDays' => $num('installWindowDays'), 'maxRedemptions' => $num('maxRedemptions'),
            'startsAt' => $num('startsAt'), 'endsAt' => $num('endsAt'), 'active' => $request->boolean('active'),
        ];
    }

    private function toForm(array $d): array
    {
        $tz = DiscountService::timezone();
        $local = fn (?int $ms) => $ms === null ? '' : \Carbon\Carbon::createFromTimestampMs($ms, $tz)->format('Y-m-d\TH:i');

        return [
            'name' => $d['name'], 'occasion' => $d['occasion'], 'description' => $d['description'], 'percent' => $d['percent'],
            'scope' => strtolower($d['scope']), 'categories' => $d['categories'], 'bookIds' => $d['bookIds'], 'audience' => strtolower($d['audience']),
            'firstInstalls' => $d['firstInstalls'], 'installWindowDays' => $d['installWindowDays'], 'maxRedemptions' => $d['maxRedemptions'],
            'startsAt' => $local($d['startsAt']), 'endsAt' => $local($d['endsAt']), 'active' => $d['active'],
        ];
    }
}
