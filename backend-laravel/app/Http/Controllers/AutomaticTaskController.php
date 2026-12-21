<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Panel\AutomaticCommandController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AutomaticTaskController extends Controller
{
    private const TEXT_BATCH_SIZE = 5;

    private const WORKFLOW = ['DOWNLOAD_GUTENBERG', 'TRANSLATE', 'BUILD_COLOPHON', 'BUILD_COVER', 'BUILD_POSTER',
        'QUALITY_CONTROL', 'BUILD_FINAL_BOOK', 'PUBLISH'];

    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'limit'=>['sometimes','integer','between:1,10'],
            'translationMaintenance'=>['sometimes','boolean'],
            'retryBook'=>['sometimes','uuid'],
            'studioInstance'=>['required','uuid'], 'textBatch'=>['required','accepted'],
            'stageSignatures'=>['required','accepted'], 'languagePreparation'=>['required','accepted'],
            'categoryStage'=>['required','accepted'], 'storeDescriptionStage'=>['required','accepted'],
            'heldLeases'=>['sometimes','array','max:10'], 'heldLeases.*'=>['uuid','distinct'],
        ]);
        $token = $request->attributes->get('developer_token_id');
        abort_unless(is_string($token), 403);
        $instance = $data['studioInstance'];
        $limit = $data['limit'] ?? 4;
        $held = $data['heldLeases'] ?? [];
        $onlyBook = $data['retryBook'] ?? null;
        return response()->json(['tasks'=>DB::transaction(function () use ($instance,$token,$limit,$held,$onlyBook) {
            DB::table('app_settings')->insertOrIgnore(['key'=>'studio_dispatch','value'=>'{}','updated_at'=>now()]);
            $dispatch = DB::table('app_settings')->where('key','studio_dispatch');
            $state = json_decode($dispatch->lockForUpdate()->value('value'),true) ?: [];
            $leases = DB::table('studio_book_work')->where('studio_instance',$instance)->where('token_id',$token)
                ->whereIn('auto_kind',$onlyBook ? ['reader'] : ['reader','text','art'])
                ->when($onlyBook, fn ($q) => $q->where('book_id',$onlyBook))
                ->whereNotNull('lease_id')->where('lease_until','>',now())->orderBy('lease_until')->get()
                ->unique('lease_id')->reject(fn ($row) => in_array($row->lease_id,$held,true));
            $tasks = [];
            $free = max(0,$limit-count(array_unique($held)));
            foreach ($leases->where('auto_kind','reader') as $lease) {
                if (count($tasks)>=$free) break;
                $book = DB::table('books')->find($lease->book_id);
                if ($book) $tasks[]=$this->preparationTask($book,$lease->preparation_language,(int)$lease->target_edition,
                    $lease->lease_id,\Illuminate\Support\Carbon::parse($lease->lease_until)->toISOString(),true);
            }
            while (count($tasks)<$free && ($reader=$this->claimPreparation($token,$instance,$onlyBook))) $tasks[]=$reader;
            if ($onlyBook || count($tasks)>=$free) return $tasks;
            foreach ($leases->whereIn('auto_kind',['text','art']) as $lease) {
                if (count($tasks)>=$free) break;
                if ($lease->auto_kind==='text') {
                    $task=StudioTextBatchController::resume($lease,$token,true);
                    if ($task) $tasks[]=$task;
                } else {
                    $book=DB::table('books')->find($lease->book_id);
                    if ($book) $tasks[]=$this->artTask($book,$lease->lease_id,
                        \Illuminate\Support\Carbon::parse($lease->lease_until)->toISOString(),
                        json_decode($lease->required_stages,true,flags:JSON_THROW_ON_ERROR));
                }
            }
            $before=count($tasks);
            while (count($tasks)<$free) {
                $artFirst=($state['next'] ?? 'art')==='art';
                $task=$artFirst ? $this->claimArtwork($token,$instance) : StudioTextBatchController::automatic($token,$instance,self::TEXT_BATCH_SIZE);
                if (!$task) $task=$artFirst ? StudioTextBatchController::automatic($token,$instance,self::TEXT_BATCH_SIZE) : $this->claimArtwork($token,$instance);
                if (!$task) break;
                $tasks[]=$task;
                $state['next']=$task['type']==='AUTO_ART' ? 'text' : 'art';
            }
            if (count($tasks)>$before) $dispatch->update(['value'=>json_encode($state,JSON_THROW_ON_ERROR),'updated_at'=>now()]);
            return $tasks;
        },3)])->header('Cache-Control','no-store');
    }

    private function claimArtwork(string $token, string $instance): ?array
    {
        $now = now();
        $poster = DB::table('book_posters')->whereColumn('book_id','books.id')->where('language','fa');
        $editionCover = DB::table('book_editions')->whereColumn('book_id','books.id')
            ->where('language','fa')->whereNotNull('storage_key')->whereNotNull('cover_sha256');
        $book = DB::table('books')->where('origin','CATALOG')->whereNull('user_publisher_id')->where('status','PUBLISHED')
            ->whereNotIn('books.id', \App\Services\Catalog\StoreDuplicates::hidden())
            ->where(function ($q) {
                $q->where('edition_number','>',0);
                if (\Illuminate\Support\Facades\Schema::hasColumn('books','listed_on_demand')) {
                    $q->orWhere('listed_on_demand',true);
                } else {
                    $q->orWhere(fn ($draft) => $draft->where('gutenberg_id','>',0)->whereNotNull('studio_process_signatures'));
                }
            })
            ->where(fn ($q) => $q->where(fn ($m) => $m->where('has_cover',false)->whereNotExists($editionCover))->orWhereNotExists($poster))
            ->whereNotExists(fn ($q) => $q->from('studio_book_work as w')->whereColumn('w.book_id','books.id')
                ->where(fn ($w) => $w->where('lease_until','>',$now)->orWhere('retry_after','>',$now)
                    ))
            ->whereNotExists(fn ($q) => $q->from('book_preparation_requests as r')->join('library_entries as e','e.id','=','r.entry_id')
                ->whereColumn('e.book_id','books.id')->whereNull('r.completed_at'))
            ->orderByDesc('edition_number')->orderBy('id');
        $book = \App\Services\Catalog\StudioPriority::artwork($book);
        if (!$book) return null;
        $stages = [];
        if (!$book->has_cover && !DB::table('book_editions')->where('book_id',$book->id)->where('language','fa')
            ->whereNotNull('storage_key')->whereNotNull('cover_sha256')->exists()) $stages[] = 'BUILD_COVER';
        if (!DB::table('book_posters')->where('book_id',$book->id)->where('language','fa')->exists()) $stages[] = 'BUILD_POSTER';
        if (!$stages) return null;
        $lease = (string) Str::uuid();
        $expiry = $now->copy()->addHours(48);
        DB::table('studio_book_work')->insertOrIgnore(['book_id'=>$book->id]);
        $work = DB::table('studio_book_work')->where('book_id',$book->id);
        $state = $work->lockForUpdate()->first();
        if ($state->lease_until && $now->lt($state->lease_until)) return null;
        $work->update(['studio_instance'=>$instance,'auto_kind'=>'art','required_stages'=>json_encode($stages),
            'token_id'=>$token,'lease_id'=>$lease,'lease_until'=>$expiry,'studio_command_id'=>null,
            'target_edition'=>$book->edition_number,'target_cover_revision'=>0,'preparation_language'=>null,'preparation_stage'=>null]);
        return $this->artTask($book,$lease,$expiry->toISOString(),$stages);
    }

    private function artTask(object $book, string $lease, string $expiry, array $stages): array
    {
        return ['id'=>$lease,'type'=>'AUTO_ART','targetLanguage'=>'fa','originalLanguage'=>$book->language,
            'stageSignatures'=>true,'stages'=>$stages,'targetEdition'=>(int)$book->edition_number,'expiresAt'=>$expiry,
            'metadataContext'=>$this->metadataContext($book),'processDefinitions'=>['standardVersions'=>array_fill_keys($stages,1)],
            'book'=>['id'=>$book->id,'title'=>$book->title,'author'=>\App\Services\Catalog\LocalizedBookPresenter::persianAuthor($book->author,json_decode($book->studio_process_signatures ?? '{}',true) ?? []) ?? $book->author,'edition'=>(int)$book->edition_number,
                'titles'=>(object) json_decode($book->titles ?? '{}',true),'gutenbergId'=>(int)$book->gutenberg_id]];
    }

    public function status(Request $request): JsonResponse
    {
        $counts = DB::table('studio_book_work')->where('lease_until','>',now())->whereNotNull('auto_kind')
            ->groupBy('auto_kind')->selectRaw('auto_kind, COUNT(DISTINCT lease_id) as tasks, COUNT(*) as books')->get();
        return response()->json(['mode'=>'automatic','active'=>$counts,'translationMaintenance'=>true,'retryBook'=>true,'linkedContents'=>1,'persianReview'=>3])->header('Cache-Control','no-store');
    }

    public function researchSource(Request $request, string $id, \App\Services\Catalog\GutenbergSourceLookup $lookup): JsonResponse
    {
        abort_unless(is_string($request->attributes->get('developer_token_id')), 403);
        $data = $request->validate([
            'online' => ['sometimes', 'boolean'],
            'title' => ['nullable', 'required_with:author', 'string', 'max:300'],
            'author' => ['nullable', 'required_with:title', 'string', 'max:200'],
        ]);
        $book = \App\Models\Book::where('origin', 'CATALOG')->whereKey($id)->firstOrFail();

        return response()->json($lookup->find($book, $data['title'] ?? null, $data['author'] ?? null, $request->boolean('online')))
            ->header('Cache-Control', 'no-store');
    }

    public function prompt(Request $request, string $stage): JsonResponse
    {
        abort_unless(is_string($request->attributes->get('developer_token_id')), 403);
        $controller = \App\Http\Controllers\Panel\AutomaticCommandController::class;
        abort_unless(isset($controller::PROMPT_STAGES[$stage]), 404);

        return response()->json(['prompt' => $controller::definitions()[$stage]['prompt'] ?? null])
            ->header('Cache-Control', 'no-store');
    }

    private function claimPreparation(string $token, string $instance, ?string $onlyBook): ?array
    {
        $now = now();
        $row = DB::table('book_preparation_requests as r')
            ->join('library_entries as e', 'e.id', '=', 'r.entry_id')
            ->join('books as b', 'b.id', '=', 'e.book_id')
            ->leftJoin('studio_book_work as w', 'w.book_id', '=', 'b.id')
            ->when($onlyBook, fn ($q) => $q->where('b.id',$onlyBook))
            ->whereNull('r.completed_at')->where('b.origin', 'CATALOG')->whereNull('b.user_publisher_id')
            ->whereIn('b.status', ['PUBLISHED', 'DRAFT'])->where('b.gutenberg_id', '>', 0)
            ->where(fn ($q) => $q->whereNull('w.lease_until')->orWhere('w.lease_until', '<=', $now))
            ->orderBy('r.created_at')->orderBy('r.entry_id')->first(['r.language', 'r.target_edition', 'b.id']);
        if (!$row) return null;
        return $this->reserveReader($row,$token,$instance);
    }

    private function reserveReader(object $row, string $token, string $instance): ?array
    {
        $now = now();
        $book = DB::table('books')->where('id', $row->id)->lockForUpdate()->first();
        DB::table('studio_book_work')->insertOrIgnore(['book_id' => $book->id]);
        $work = DB::table('studio_book_work')->where('book_id', $book->id);
        $state = $work->lockForUpdate()->first();
        if ($state->lease_until && $now->lt($state->lease_until)) return null;
        $lease = (string) Str::uuid();
        $expiry = $now->copy()->addHours(48);
        $task = $this->preparationTask($book, $row->language, (int) $row->target_edition, $lease, $expiry->toISOString(), true);
        $work->update(['studio_instance'=>$instance,'auto_kind'=>'reader','required_stages'=>json_encode($task['stages']),'studio_command_id' => null, 'preparation_language' => $row->language, 'preparation_stage' => null,
            'preparation_worker' => null, 'preparation_progress' => null, 'lease_id' => $lease,
            'token_id' => $token, 'target_cover_revision' => 0, 'target_edition' => $row->target_edition, 'lease_until' => $expiry]);
        return $task;
    }

    private function preparationTask(object $book, string $language, int $target, string $lease, string $expiry, bool $versionTwo): array
    {
        $sources = json_decode($book->source_languages ?? '[]', true) ?: [];
        $source = in_array($language, $sources, true) ? $language : (count($sources) === 1 ? $sources[0] : null);
        $legacy = $language === 'fa' && $book->language === 'fa' && $book->has_pdf
            && (int)$book->edition_number > 0 && (int)$book->edition_number < 4 && $target === 4;
        if ($legacy) $source = null;
        $stages = self::WORKFLOW;
        if ($versionTwo) array_splice($stages, 1, 0, (int) $target === 4 ? ['ENRICH_METADATA', 'WRITE_STORE_DESCRIPTION', 'SET_CATEGORIES'] : ['ENRICH_METADATA']);
        if ($source === $language) $stages = array_values(array_diff($stages, ['TRANSLATE']));
        return ['id' => $lease, 'type' => 'READER_PREPARATION', 'targetEdition' => (int) $target,
            'sourceLanguage' => $source, 'targetLanguage' => $language, 'originalLanguage' => $book->language,
            'stages' => $stages, 'expiresAt' => $expiry,
            ...($versionTwo ? ['stageSignatures' => true, 'processDefinitions'=>['explicitStages'=>true,'linkedContents'=>['version'=>1,'numbered'=>true,'singleLine'=>true],'persianReview'=>3,'restoreTranslation'=>$legacy],
                'publishLanguages' => array_values(array_unique(array_filter([$language, $source]))),
                'metadataContext' => $this->metadataContext($book)] : []),
            'book' => ['id' => $book->id, 'title' => $book->title, 'titles' => (object) json_decode($book->titles ?? '{}', true),
                'languages' => $sources, 'author' => $book->author, 'edition' => (int) $book->edition_number, 'gutenbergId' => (int) $book->gutenberg_id]];
    }

    private function metadataContext(object $book): array
    {
        $descriptions = json_decode($book->localized_descriptions ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        if (filled($book->description)) $descriptions[$book->language ?: 'fa'] = $book->description;
        $assigned = DB::table('book_categories')->join('categories', 'categories.id', '=', 'book_categories.category_id')
            ->where('book_categories.book_id', $book->id)->pluck('categories.slug')->all();

        return ['descriptions' => (object) $descriptions, 'assignedCategories' => $assigned,
            'categories' => $assigned === [] ? DB::table('categories')->orderBy('slug')
                ->get(['slug', 'name_fa', 'name_en'])->all() : [], 'primaryLanguage' => $book->language];
    }

}
















