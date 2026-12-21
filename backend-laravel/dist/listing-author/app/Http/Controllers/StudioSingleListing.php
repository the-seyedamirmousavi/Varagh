<?php

namespace App\Http\Controllers;

use App\Models\Book;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class StudioSingleListing
{
    public const STAGES = ['TRANSLATE_TITLE', 'WRITE_STORE_DESCRIPTION', 'TRANSLATE_AUTHOR'];

    public const NOTE = 'BOOK_NOTE';

    private static function existing(object $book): array
    {
        $fa = $book->language === 'fa';
        return array_filter([
            'TRANSLATE_AUTHOR'=>\App\Services\Catalog\LocalizedBookPresenter::persianAuthor(
                $book->author, json_decode($book->studio_process_signatures ?? '{}',true) ?? []),
            'TRANSLATE_TITLE' => $fa ? $book->title : (json_decode($book->titles ?? '{}',true)['fa'] ?? ''),
            'WRITE_STORE_DESCRIPTION' => ($fa && filled($book->description)) ? $book->description
                : (json_decode($book->localized_descriptions ?? '{}',true)['fa'] ?? ''),
        ], fn ($text) => filled($text));
    }

    private static function missing(object $book, string $note): array
    {
        $values = self::existing($book) + [self::NOTE => $note];
        $required = ['TRANSLATE_TITLE'=>'titles','WRITE_STORE_DESCRIPTION'=>'descriptions',self::NOTE=>'book_note'];
        if (filled($book->author)) $required['TRANSLATE_AUTHOR'] = 'authors';
        foreach (json_decode($book->studio_process_signatures ?? '{}',true) ?? [] as $key=>$receipt) {
            $stage = $receipt['stage'] ?? '';
            if (!isset($required[$stage]) || blank($values[$stage] ?? null)
                || ($receipt['bookId'] ?? null) !== $book->id || ($receipt['language'] ?? '') !== 'fa'
                || ($receipt['edition'] ?? null) !== 0 || ($receipt['version'] ?? 0) < 1
                || ($receipt['signature'] ?? null) !== $key
                || ($receipt['files'][$required[$stage]] ?? '') !== hash('sha256',$values[$stage])) continue;
            if ($stage === 'TRANSLATE_TITLE' && ($receipt['sourceTitleSha256'] ?? '') !== hash('sha256',$book->title)) continue;
            // Recreate the signing order even when a JSON column reordered the keys.
            $payload = [];
            foreach (['bookId','lease','edition','stage','language','version','algorithm','model','files','studio',
                'provider','sourceAuthorSha256','authorName','sourceTitleSha256','titleSha256','descriptionSha256'] as $field) {
                if (array_key_exists($field,$receipt)) $payload[$field] = $receipt[$field];
            }
            if (hash_equals(hash_hmac('sha256',json_encode($payload,JSON_THROW_ON_ERROR),(string)config('app.key')),(string)$key))
                unset($required[$stage]);
        }
        return array_keys($required);
    }

    private static function publish(string $id): void
    {
        $changes = ['status'=>'PUBLISHED','access'=>'GOLD','published_at'=>now(),'updated_at'=>now()];
        if (once(fn () => \Illuminate\Support\Facades\Schema::hasColumn('books','listed_on_demand'))) {
            $changes['listed_on_demand'] = true;
        }
        DB::table('books')->where('id',$id)->where('status','DRAFT')->update($changes);
    }

    private static function sourceHash(object $book): string
    {
        return hash('sha256', json_encode([$book->title, $book->author, $book->language, $book->description, self::existing($book)], JSON_THROW_ON_ERROR));
    }

    private static function item(object $book, array $entry): ?array
    {
        $book->categorized = $book->poster = false;
        $stages = $entry['stages'];
        if (!$stages) return null;
        return ['id' => $book->id, 'title' => $book->title, 'author' => $book->author,
            'existing'=>self::existing($book), 'source' => mb_substr(strip_tags($book->description ?? ''), 0, 600), 'stages' => $stages];
    }

    private static function task(string $command, string $lease, string $expiry, array $items): array
    {
        return ['type' => 'TEXT_BATCH', 'id' => $lease, 'commandId' => $command,
            'targetLanguage' => 'fa', 'expiresAt' => $expiry, 'stageSignatures' => true,
            'book' => ['id' => $command, 'title' => 'متن فارسی · '.count($items).' کتاب'],
            'stages' => array_values(array_intersect([...self::STAGES,self::NOTE], array_merge(...array_column($items, 'stages')))),
            'metadataContext' => ['items' => $items]];
    }

    public function run(Request $request, string $id, StudioStageResultController $results)
    {
        $token = $request->attributes->get('developer_token_id');
        abort_unless(is_string($token) && $id === 'fab47636-189b-498c-bdce-55d0bb87f67c',403);
        return DB::transaction(function () use ($token,$request,$id,$results) {
            $source = DB::table('books')->where('id',$id)->where('origin','CATALOG')
                ->whereNull('user_publisher_id')->where('gutenberg_id',113)->where('language','en')
                ->where('title','The Secret Garden')->where('status','PUBLISHED')->where('access','GOLD')
                ->where('edition_number',0)->where('has_pdf',false)->where('has_cover',false)
                ->where('audio_track_count',0)->lockForUpdate()->first();
            abort_unless($source,409);
            abort_if(DB::table('studio_book_work')->where('book_id',$id)->where('lease_until','>',now())->lockForUpdate()->first(),409);
            abort_if(DB::table('book_preparation_requests as r')->join('library_entries as e','e.id','=','r.entry_id')
                ->where('e.book_id',$id)->whereNull('r.completed_at')->exists(),409);
            $actor = DB::table('users')->where('username','varagh_ai')->where('enabled',true)
                ->where('is_ai',true)->where('ai_skill','book_context')->first();
            abort_unless($actor,409);
            $note = DB::table('book_reviews')->where('book_id',$id)->where('user_id',$actor->id)->where('stars',0)->where('hidden',false)->lockForUpdate()->first();
            abort_unless($note && $source->author === 'Burnett, Frances Hodgson, 1849-1924',409);
            $old = self::existing($source);
            abort_if(isset($old['TRANSLATE_AUTHOR']),409);
            $stages = self::missing($source,$note->body);
            abort_if(array_diff($stages,['TRANSLATE_AUTHOR','WRITE_STORE_DESCRIPTION']),409);
            if (isset($old['WRITE_STORE_DESCRIPTION'])) abort_if(in_array('WRITE_STORE_DESCRIPTION',$stages,true),409);
            $config = ['profileId'=>$actor->id,'listInStore'=>false];
            $item = self::item($source,['stages'=>['TRANSLATE_AUTHOR','WRITE_STORE_DESCRIPTION',self::NOTE]]);
            unset($item['existing']['WRITE_STORE_DESCRIPTION']);
            $item['source'] = 'Mary Lennox comes to her a remote estate in Yorkshire. A robin helps her find a locked garden. Dickon and Colin become part of her story. Avoid spoilers.';
            $hash = hash_hmac('sha256',$id.'|'.$token.'|'.self::sourceHash($source),config('app.key'));
            $lease = substr($hash,0,8).'-'.substr($hash,8,4).'-4'.substr($hash,13,3).'-8'.substr($hash,17,3).'-'.substr($hash,20,12);
            if (!$request->has('items')) {
                abort_unless($request->boolean('textBatch') && $request->integer('limit') === 1,422);
                $task = self::task($id,$lease,now()->addMinutes(30)->toISOString(),[$item]);
                $task['book']['title'] = $source->title;
                return response()->json(['tasks'=>[$task]]);
            }
        $data = $request->validate([
            'commandId' => 'required|uuid', 'lease' => 'required|uuid',
            'items' => 'present|array|max:500', 'models' => 'present|array:TRANSLATE_TITLE,TRANSLATE_AUTHOR,WRITE_STORE_DESCRIPTION,BOOK_NOTE',
            'models.*.version' => 'required|integer|between:1,2147483647',
            'models.*.language' => 'required|in:fa',
            'models.*.model' => 'required|string|max:200', 'models.*.provider' => ['required','regex:/^[a-z0-9_-]{1,48}$/D'],
        ]);
            abort_unless($data['lease']===$lease && $data['commandId']===$id && array_keys($data['items'])===[$id],409);
            $values = $data['items'][$id];
            abort_unless($this->valid($item,$values,$data['models']),422);
            $book = (new Book)->newFromBuilder((array)$source);
            abort_unless($data['models']['TRANSLATE_AUTHOR']['version']===1 && $data['models']['WRITE_STORE_DESCRIPTION']['version']===2
                && $data['models'][self::NOTE]['version']===2 && mb_strlen($values['WRITE_STORE_DESCRIPTION']) >= 300,422);
            $texts = $book->localized_descriptions ?? [];
            unset($texts['fa']);
            $book->localized_descriptions = $texts;
                $newNote = null;
                foreach ($item['stages'] as $stage) {
                    $field = match ($stage) { 'TRANSLATE_TITLE'=>'titles', 'TRANSLATE_AUTHOR'=>'authors', default=>'descriptions' };
                    $value = trim($values[$stage]);
                    if ($stage === self::NOTE) {
                        $newNote = $value;
                        $field = 'book_note';
                    }
                    $results->record($book, ['stage' => $stage, 'lease' => $lease, 'edition' => 0,
                        'version' => (int)$data['models'][$stage]['version'],
                        'algorithm' => 'varagh-standard-'.strtolower(str_replace('_','-',$stage)).'-v'.(int)$data['models'][$stage]['version'],
                        'files' => [$field => hash('sha256', $value)],
                        'metadata' => [$field => ['fa' => $value]], 'provider' => $data['models'][$stage]['provider'],
                        'model' => isset($item['existing'][$stage]) ? 'existing-text' : $data['models'][$stage]['model']], $token, 'fa', true);
                }
                // The note API requires visibility. All required signatures, listing and book_note commit atomically.
                abort_if(self::missing((object)$book->refresh()->getAttributes(), $newNote ?? $note->body ?? ''),409);
                if ($config['listInStore'] ?? false) self::publish($id);
                if ($newNote !== null) {
                    app(\App\Services\Identity\AiProfiles::class)->act(request()->attributes->get('auth_user_id'),
                        ['action'=>'book_note','profileId'=>$config['profileId'],'targetId'=>$id,'body'=>$newNote]);
                }
            return response()->json(['completed'=>1,'failed'=>0]);
        });
    }

    private function valid(array $item, mixed $values, array $models): bool
    {
        if (!is_array($values)) return false;
        foreach ($item['stages'] as $stage) {
            $text = $values[$stage] ?? null;
            if (!isset($models[$stage]) || !is_string($text)
                || (isset($item['existing'][$stage]) && trim($text) !== $item['existing'][$stage]) || strip_tags($text) !== $text
                || !preg_match('/(?=\p{Arabic})\p{L}/u', $text) || preg_match('/[a-z]/i', $text)) return false;
            if ($stage === 'TRANSLATE_AUTHOR' && (mb_strlen($text)>200 || preg_match('/[\\p{N}\\r\\n]/u',$text))) return false;
            if ($stage === self::STAGES[0] && (mb_strlen($text) > 300 || preg_match('/\R/u', $text))) return false;
            if ($stage === self::NOTE && (mb_strlen($text) < 15 || mb_strlen($text) > 400
                || preg_match('/هوش مصنوعی|ورق‌یار|ناشر|ترجمه|فرایند تولید|شرایط انتشار|قوانین/u',$text))) return false;
            if ($stage === self::STAGES[1] && (mb_strlen($text) < 20 || mb_strlen($text) > 3000)) return false;
        }
        return true;
    }
}

