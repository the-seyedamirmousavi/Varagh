<?php

namespace App\Http\Controllers;

use App\Models\Book;
use App\Models\BookEdition;
use App\Services\Catalog\CatalogService;
use App\Support\ApiException;
use App\Support\QrSvg;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

/**
 * The public website: a short tour of Varagh and its books that ends at the app's download page (store button
 * and a QR code). Server-rendered from the same catalog as the app, so it is fast and search engines can read it.
 */
class SiteController extends Controller
{
    private const PAGE_SIZE = 24;

    public function __construct(private readonly CatalogService $catalog)
    {
    }

    public function home(): View
    {
        $featured = $this->catalog->featured(12, null);
        $recent = $this->catalog->recent(12, null);

        return view('site.home', [
            'featured' => $featured,
            'recent' => $recent,
            'categories' => $this->catalog->categories(),
            'stats' => $this->stats(),
        ] + $this->download());
    }

    public function books(Request $request): View
    {
        $q = trim((string) $request->query('q', ''));
        $category = trim((string) $request->query('category', ''));
        $page = max(0, (int) $request->query('page', 0));
        $result = $this->catalog->list($q === '' ? null : $q, $category === '' ? null : $category, null, null, null,
            'RECENT', $page, self::PAGE_SIZE, null, publicPage: true);
        $categories = $this->catalog->categories();

        return view('site.books', [
            'books' => $result['items'],
            'noIndex' => $q !== '' || !$result['items'] || ($category !== '' && !collect($categories)->contains('slug',$category)),
            'page' => $result['page'],
            'totalPages' => $result['totalPages'],
            'total' => $result['totalItems'],
            'q' => $q,
            'category' => collect($categories)->firstWhere('slug', $category),
            'categories' => $categories,
        ] + $this->download());
    }

    public function book(string $id): View|Response
    {
        try {
            $book = $this->catalog->detail($id, null);
        } catch (ApiException) {
            return response()->view('site.missing', $this->download(), 404);
        }
        $edition = collect($book['editions'] ?? [])->firstWhere('language','fa');
        $book['coverUrl'] ??= $edition['coverUrl'] ?? null;
        $book['description'] ??= $edition['description'] ?? null;
        $noIndex = !$this->indexable()->whereKey($id)->exists();
        $slug = $book['categories'][0]['slug'] ?? null;
        $related = $slug === null ? [] : array_values(array_filter(
            $this->catalog->list(null, $slug, null, null, null, 'RECENT', 0, 9, null, publicPage: true)['items'],
            fn ($b) => $b['id'] !== $book['id'],
        ));

        return view('site.book', ['book' => $book, 'noIndex'=>$noIndex, 'related' => array_slice($related, 0, 8)] + $this->download());
    }

    public function downloadPage(): View
    {
        return view('site.download', $this->download() + ['stats' => $this->stats()]);
    }

    /** A friend's invitation link: who invited, their code to enter in the app, and where to get it. */
    public function invite(string $code): View
    {
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));
        $userId = $code === '' ? null : \Illuminate\Support\Facades\DB::table('referral_codes')->where('code', $code)->value('user_id');
        $user = $userId === null ? null : \App\Models\User::find($userId);

        return view('site.invite', $this->download() + [
            'code' => $user === null ? null : $code,
            'inviter' => $user === null ? null : ($user->display_name ?: $user->username),
            'every' => (int) config('varagh.referral.every', 10),
        ]);
    }

    private function indexable(): \Illuminate\Database\Eloquent\Builder
    {
        return $this->catalog->storeVisible(Book::query())
            ->whereRaw("trim(books.title) <> ''")
            ->where(function ($query) {
                $query->where('has_pdf',true)
                    ->orWhere(fn ($q) => $q->where('audiobook_enabled',true)->where('audio_track_count','>',0))
                    ->orWhereRaw("trim(books.description) <> ''")
                    ->orWhere('localized_descriptions->fa','<>','')
                    ->orWhere('localized_descriptions->en','<>','')
                    ->orWhereExists(fn ($q) => $q->from('book_editions')->whereColumn('book_id','books.id')->whereNotNull('storage_key'));
            });
    }

    public function sitemap(Request $request, ?int $part = null): Response
    {
        $query = $this->indexable();
        $pages = max(1,(int)ceil($query->count()/5000));
        abort_if($part !== null && ($part < 1 || $part > $pages),404);
        $index = $part === null && $pages > 1;
        $root = $index ? 'sitemapindex' : 'urlset';
        $element = $index ? 'sitemap' : 'url';
        $urls = [];
        if ($index) {
            for ($n=1; $n <= $pages; $n++) $urls[] = route('site.sitemap.part',$n);
        } else {
            if (($part ?? 1) === 1) $urls = [route('site.home'),route('site.books'),route('site.download')];
            foreach ($query->orderBy('books.id')->forPage($part ?? 1,5000)->pluck('books.id') as $id) {
                $urls[] = route('site.book',$id);
            }
        }
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."<{$root} xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">";
        foreach ($urls as $url) $xml .= "<{$element}><loc>".e($url)."</loc></{$element}>";
        $response = response($xml."</{$root}>",200,['Content-Type'=>'application/xml; charset=UTF-8']);
        $response->setPrivate()->setMaxAge(0)->setEtag(hash('sha256',$response->getContent()));
        $response->isNotModified($request);
        return $response;
    }

    /** Where to get the app, and its QR code (every page has a way to download). */
    private function download(): array
    {
        $url = (string) config('varagh.site.download_url');

        return [
            'downloadUrl' => $url,
            'qr' => request()->routeIs('site.books') ? '' : QrSvg::render($url),
            'secondStoreUrl' => (string) config('varagh.site.second_store_url'),
            'secondStoreName' => (string) config('varagh.site.second_store_name'),
        ];
    }

    /** Live numbers for the home page, cached for a few minutes. */
    private function stats(): array
    {
        return Cache::remember('site.stats', 300, function () {
            $store = $this->catalog->storeVisible(Book::query());
            $ids = (clone $store)->select('books.id');

            return [
                'books' => (clone $store)->count(),
                'free' => (clone $store)->where('access', 'FREE')->count(),
                'languages' => max(1, (clone $store)->distinct()->pluck('language')
                    ->merge(BookEdition::whereIn('book_id', $ids)->whereNotNull('storage_key')->distinct()->pluck('language'))->unique()->count()),
                'audio' => (clone $store)->where('audiobook_enabled', true)->where('audio_track_count', '>', 0)->count(),
            ];
        });
    }
}
