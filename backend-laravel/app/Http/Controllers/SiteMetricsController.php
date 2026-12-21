<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class SiteMetricsController
{
    public function __invoke(Request $request)
    {
        $data = $request->validate([
            'event'=>'required|in:page_view,book_view,book_click,app_download_click,search',
            'source'=>'required|in:Google,Bing,ChatGPT,Gemini,Perplexity,Social,Direct,Unknown',
        ]);
        $source = $request->session()->get('entry_source') ?? $data['source'];
        $request->session()->put('entry_source',$source);
        $event = $data['event'];
        self::countEvent($event,$source);
        if (in_array($event,['page_view','app_download_click'],true)) {
            $flag = 'counted_'.$event;
            if ($request->session()->get($flag) !== today()->toDateString()) {
                self::countEvent($event === 'page_view' ? 'visitors' : 'download_visitors',$source);
                $request->session()->put($flag,today()->toDateString());
            }
        }
        return response()->noContent();
    }

    public static function countEvent(string $event, string $source): void
    {
        $keys = ['day'=>today()->toDateString(),'event'=>$event,'source'=>$source];
        DB::table('site_metrics')->insertOrIgnore($keys + ['hits'=>0]);
        DB::table('site_metrics')->where($keys)->increment('hits');
    }
}
