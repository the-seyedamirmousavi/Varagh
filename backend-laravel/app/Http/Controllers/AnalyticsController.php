<?php

namespace App\Http\Controllers;

use App\Services\Analytics\AnalyticsInsights;
use App\Services\Analytics\AnalyticsReading;
use App\Services\Analytics\AnalyticsService;
use App\Support\CurrentUser;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The app reports what readers do (no sign-in needed: the first launch is exactly what is interesting) and
 * the admin analyses it. The reporting endpoints are public and rate limited; the install id is a random
 * value only the phone knows, which is also what authorises erasing its data.
 */
class AnalyticsController extends Controller
{
    public function __construct(private readonly AnalyticsService $analytics)
    {
    }

    /** Report a batch of usage events (up to 100). Safe to retry: events carry ids. */
    public function ingest(Request $request): JsonResponse
    {
        $data = $request->validate([
            'installId' => ['required', 'uuid'],
            'sessionId' => ['nullable', 'uuid'],
            'appVersion' => ['nullable', 'string', 'max:32'],
            'platform' => ['nullable', 'string', 'max:16'],
            'osVersion' => ['nullable', 'string', 'max:32'],
            'deviceModel' => ['nullable', 'string', 'max:64'],
            'locale' => ['nullable', 'string', 'max:255'],
            'events' => ['required', 'array', 'min:1', 'max:100'],
            'events.*.eventId' => ['required', 'uuid'],
            'events.*.name' => ['required', 'string', 'regex:/^[a-z0-9_.]{2,48}$/'],
            'events.*.screen' => ['nullable', 'string', 'max:48'],
            'events.*.openIndex' => ['nullable', 'integer'],
            'events.*.clientTime' => ['required', 'integer'],
            'events.*.props' => ['nullable', 'array'],
        ]);
        // validated() drops nested free-form props keys that have no rule; take them from the raw input
        foreach ($data['events'] as $i => $event) {
            $data['events'][$i]['props'] = $request->input("events.$i.props");
        }

        return response()->json($this->analytics->ingest($data, CurrentUser::id()));
    }

    /** Erase everything stored about one installation. */
    public function erase(string $installId): Response
    {
        $this->analytics->deleteInstall($installId);

        return response()->noContent();
    }

    // ---------------------------------------------------------------- admin

    /** Overview of usage: installs, how often the app is opened, first-launch behaviour, top screens/searches/books, daily activity. */
    public function summary(Request $request): JsonResponse
    {
        return response()->json($this->analytics->summary((int) $request->query('days', 30)));
    }

    /** Every installation with how many times it opened the app. */
    public function installs(Request $request): JsonResponse
    {
        return response()->json($this->analytics->installs((int) $request->query('page', 0), (int) $request->query('size', 50)));
    }

    /** How readers move between screens: visits, time on screen, tab taps, transitions, how many times each reader came back to a screen. */
    public function flow(Request $request, AnalyticsInsights $insights): JsonResponse
    {
        return response()->json($insights->flow((int) $request->query('days', 30)));
    }

    /** One installation: totals per screen/tab/event and its full timeline, launch by launch. */
    public function install(AnalyticsInsights $insights, string $installId): JsonResponse
    {
        return response()->json($insights->installDetail($installId));
    }

    /** Reading time per day (all devices, and per device) for the last days; every day listed, zeros included. */
    public function reading(Request $request): JsonResponse
    {
        $request->validate(['installId' => ['nullable', 'uuid']]);

        return response()->json(AnalyticsReading::report((int) $request->query('days', 30), $request->query('installId')));
    }

    /** One row per device and day: minutes read, sessions, pages. For a spreadsheet. */
    public function readingExport(): StreamedResponse
    {
        return response()->streamDownload(function () {
            echo "\xEF\xBB\xBF".implode(',', ['install_id', 'day', 'minutes', 'seconds', 'sessions', 'pages', 'device_model', 'app_version'])."\r\n";
            AnalyticsReading::export(function (object $r) {
                echo implode(',', array_map(self::csv(...), [$r->install_id, $r->day, round($r->seconds / 60, 1), $r->seconds, $r->sessions, $r->pages, $r->device_model, $r->app_version]))."\r\n";
            });
        }, 'varagh-reading-per-day.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** The raw event log, newest first. Filter by install, event name, time range, first launch only. */
    public function events(Request $request): JsonResponse
    {
        return response()->json($this->analytics->events($this->filter($request), (int) $request->query('page', 0), (int) $request->query('size', 100)));
    }

    /** The full log as CSV (for a spreadsheet or pandas). Same filters; at most 500000 rows. */
    public function export(Request $request): StreamedResponse
    {
        $filter = $this->filter($request);
        $limit = (int) $request->query('limit', 100000);
        $columns = ['id', 'time', 'install_id', 'session_id', 'user_id', 'open_index', 'install_open_count', 'name', 'screen', 'props',
            'app_version', 'platform', 'os_version', 'device_model', 'locale'];

        return response()->streamDownload(function () use ($filter, $limit, $columns) {
            echo "\xEF\xBB\xBF"; // lets Excel read Persian text correctly
            echo implode(',', $columns)."\r\n";
            $this->analytics->export($filter, $limit, function (object $r) {
                $cells = [
                    $r->id, Carbon::parse($r->client_time, 'UTC')->toIso8601ZuluString(), $r->install_id, $r->session_id, $r->user_id,
                    $r->open_index, $r->install_open_count, $r->name, $r->screen, $r->props, $r->app_version, $r->platform,
                    $r->os_version, $r->device_model, $r->locale,
                ];
                echo implode(',', array_map(self::csv(...), $cells))."\r\n";
            });
        }, 'varagh-analytics.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function filter(Request $request): array
    {
        $request->validate(['installId' => ['nullable', 'uuid'], 'from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);

        return [
            'installId' => $request->query('installId'),
            'name' => $request->query('name'),
            'from' => $request->query('from') ? Carbon::parse($request->query('from')) : null,
            'to' => $request->query('to') ? Carbon::parse($request->query('to')) : null,
            'firstLaunchOnly' => $request->boolean('firstLaunchOnly'),
        ];
    }

    /** Quotes a cell, and defuses spreadsheet formulas: book titles come from files readers chose. */
    public static function csv(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        $v = (string) $value;
        if ($v !== '' && str_contains("=+-@\t\r", $v[0])) {
            $v = "'".$v;
        }

        return '"'.str_replace('"', '""', $v).'"';
    }
}
