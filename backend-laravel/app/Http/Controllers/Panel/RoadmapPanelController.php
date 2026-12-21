<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Services\AuditService;
use App\Services\Roadmap\Roadmap;
use App\Support\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** «نقشهٔ اهداف»: where we are on the way (resources/roadmap.json), and the values and phase the admin sets by hand. */
class RoadmapPanelController extends Controller
{
    public function __construct(private readonly Roadmap $roadmap, private readonly AuditService $audit)
    {
    }

    public function index(): View
    {
        return view('panel.roadmap', ['map' => $this->roadmap->state()]);
    }

    /** A value for a criterion with no data yet; percentages are typed as percents (15 means 15٪). Empty removes it. */
    public function manual(Request $request): RedirectResponse
    {
        $data = $request->validate(['metric' => ['required', 'string', 'max:60'], 'value' => ['nullable', 'numeric', 'min:0']]);
        $criterion = collect(Roadmap::definition())->flatMap(fn ($p) => $p['criteria'] ?? [])->firstWhere('metric', $data['metric']);
        if ($criterion === null) {
            return back()->with('error', 'این شاخص در نقشه نیست.');
        }
        $value = ($data['value'] ?? '') === '' ? null : (float) $data['value'];
        if ($value !== null && ($criterion['format'] ?? null) === 'percent') {
            $value /= 100;
        }
        $this->roadmap->setManual($data['metric'], $value);
        $this->audit->admin(CurrentUser::requireId(), 'ROADMAP_UPDATED', 'Roadmap', null, $criterion['label'].($value === null ? ' (پاک شد)' : ''));

        return back()->with('ok', $value === null ? 'مقدار دستی «'.$criterion['label'].'» پاک شد.' : 'مقدار «'.$criterion['label'].'» ثبت شد.');
    }

    /** The current phase by hand, or "auto" to work it out from the criteria. */
    public function phase(Request $request): RedirectResponse
    {
        $id = (string) $request->input('phase', 'auto');
        $ids = array_column(Roadmap::definition(), 'id');
        if ($id !== 'auto' && ! in_array($id, $ids, true)) {
            return back()->with('error', 'این فاز در نقشه نیست.');
        }
        $this->roadmap->setPhase($id === 'auto' ? null : $id);
        $this->audit->admin(CurrentUser::requireId(), 'ROADMAP_UPDATED', 'Roadmap', null, $id === 'auto' ? 'فاز خودکار' : 'فاز '.$id);

        return back()->with('ok', $id === 'auto' ? 'فاز فعلی دوباره از روی شاخص‌ها تعیین می‌شود.' : 'فاز فعلی دستی تعیین شد.');
    }

    public function refresh(): RedirectResponse
    {
        $this->roadmap->refresh();

        return back()->with('ok', 'شاخص‌ها دوباره اندازه گرفته شدند.');
    }
}
