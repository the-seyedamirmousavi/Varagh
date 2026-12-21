<?php

namespace App\Http\Controllers;

use App\Models\Book;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class StudioSingleListing
{
    public const STAGES = ['TRANSLATE_TITLE', 'WRITE_STORE_DESCRIPTION'];

    public const NOTE = 'BOOK_NOTE';

    private static function existing(object $book): array
    {
        $fa = $book->language === 'fa';
        return array_filter([
            'TRANSLATE_TITLE' => $fa ? $book->title : (json_decode($book->titles ?? '{}',true)['fa'] ?? ''),
            'WRITE_STORE_DESCRIPTION' => ($fa && filled($book->description)) ? $book->description
                : (json_decode($book->localized_descriptions ?? '{}',true)['fa'] ?? ''),
        ], fn ($text) => filled($text));
    }

    private static function missing(object $book, string $note): array
    {
        $values = self::existing($book) + [self::NOTE => $note];
        $required = ['TRANSLATE_TITLE'=>'titles','WRITE_STORE_DESCRIPTION'=>'descriptions',self::NOTE=>'book_note'];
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
                'provider','sourceTitleSha256','titleSha256','descriptionSha256'] as $field) {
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
        try {
        return DB::transaction(function () use ($token,$request,$id,$results) {
            $source = DB::table('books')->where('id',$id)->where('origin','CATALOG')
                ->whereNull('user_publisher_id')->where('gutenberg_id',113)->where('language','en')
                ->where('title','The Secret Garden')->where('status','DRAFT')->where('access','GOLD')
                ->where('edition_number',0)->where('has_pdf',false)->where('has_cover',false)
                ->where('audio_track_count',0)->lockForUpdate()->first();
            abort_unless($source && empty(json_decode($source->studio_process_signatures ?? '{}',true)),409);
            abort_if(DB::table('studio_book_work')->where('book_id',$id)->where('lease_until','>',now())->lockForUpdate()->first(),409);
            abort_if(DB::table('book_preparation_requests as r')->join('library_entries as e','e.id','=','r.entry_id')
                ->where('e.book_id',$id)->whereNull('r.completed_at')->exists(),409);
            $actor = DB::table('users')->where('username','varagh_ai')->where('enabled',true)
                ->where('is_ai',true)->where('ai_skill','book_context')->first();
            abort_unless($actor && !DB::table('book_reviews')->where('book_id',$id)->where('user_id',$actor->id)->exists(),409);
            $config = ['profileId'=>$actor->id,'listInStore'=>true];
            $item = self::item($source,['stages'=>[...self::STAGES,self::NOTE]]);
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
            'items' => 'present|array|max:500', 'models' => 'present|array:TRANSLATE_TITLE,WRITE_STORE_DESCRIPTION,BOOK_NOTE',
            'models.*.version' => 'required|integer|between:1,2147483647',
            'models.*.language' => 'required|in:fa',
            'models.*.model' => 'required|string|max:200', 'models.*.provider' => ['required','regex:/^[a-z0-9_-]{1,48}$/D'],
        ]);
            abort_unless($data['lease']===$lease && $data['commandId']===$id && array_keys($data['items'])===[$id],409);
            $values = $data['items'][$id];
            abort_unless($this->valid($item,$values,$data['models']),422);
            $book = (new Book)->newFromBuilder((array)$source);
                $newNote = null;
                foreach ($item['stages'] as $stage) {
                    $field = $stage === self::STAGES[0] ? 'titles' : 'descriptions';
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
                // The note API requires visibility. All three signatures, listing and book_note commit atomically.
                abort_if(self::missing((object)$book->getAttributes(), $newNote ?? $note->body ?? ''),409);
                if ($config['listInStore'] ?? false) self::publish($id);
                if ($newNote !== null) {
                    app(\App\Services\Identity\AiProfiles::class)->act(request()->attributes->get('auth_user_id'),
                        ['action'=>'book_note','profileId'=>$config['profileId'],'targetId'=>$id,'body'=>$newNote]);
                }
            return response()->json(['completed'=>1,'failed'=>0]);
        });
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface|\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            $failure = $e instanceof \Illuminate\Database\QueryException ? ($e->errorInfo[1] ?? 'database') : class_basename($e);
            $location = match(true) {
                str_contains($e->getMessage(),'listed_on_demand') => 'listing-column',
                str_contains($e->getMessage(),'auth_user_id') => 'actor',
                str_contains($e->getMessage(),'localized_descriptions') => 'description-column',
                str_contains($e->getMessage(),'studio_process_signatures') => 'receipt-column',
                default => basename($e->getFile()).'-'.$e->getLine(),
            };
            return response()->json(['code'=>'LISTING_FAILED','failure'=>$failure,'location'=>$location],500);
        }
    }

    private function valid(array $item, mixed $values, array $models): bool
    {
        if (!is_array($values)) return false;
        foreach ($item['stages'] as $stage) {
            $text = $values[$stage] ?? null;
            if (!isset($models[$stage]) || !is_string($text)
                || (isset($item['existing'][$stage]) && trim($text) !== $item['existing'][$stage]) || strip_tags($text) !== $text
                || !preg_match('/(?=\p{Arabic})\p{L}/u', $text) || preg_match('/[a-z]/i', $text)) return false;
            if ($stage === self::STAGES[0] && (mb_strlen($text) > 300 || preg_match('/\R/u', $text))) return false;
            if ($stage === self::NOTE && (mb_strlen($text) < 15 || mb_strlen($text) > 400
                || preg_match('/هوش مصنوعی|ورق‌یار|ناشر|ترجمه|فرایند تولید|شرایط انتشار|قوانین/u',$text))) return false;
            if ($stage === self::STAGES[1] && (mb_strlen($text) < 20 || mb_strlen($text) > 3000)) return false;
        }
        return true;
    }
}

