<?php

namespace App\Http\Controllers;

use App\Models\Book;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class StudioTextBatchController
{
    public const STAGES = ['TRANSLATE_TITLE', 'WRITE_STORE_DESCRIPTION', 'TRANSLATE_AUTHOR'];

    public const NOTE = 'BOOK_NOTE';

    public static function automatic(string $token, string $instance, int $limit): ?array
    {
        $actor = \App\Models\User::where('username', 'varagh_ai')->where('enabled', true)
            ->where('is_ai', true)->where('ai_skill', 'book_context')->first();
        if (!$actor) return null;
        $books = StudioCatalogCommandController::eligible()->where('status','DRAFT')
            ->whereNotExists(fn ($q) => $q->from('studio_book_work as w')->whereColumn('w.book_id','books.id')
                ->where(fn ($w) => $w->where('lease_until','>',now())->orWhere('retry_after','>',now())))
            ->whereNotExists(fn ($q) => $q->from('book_preparation_requests as r')
                ->join('library_entries as e','e.id','=','r.entry_id')->whereColumn('e.book_id','books.id')->whereNull('r.completed_at'))
            ->orderBy('gutenberg_id')->orderBy('id');
        $books = \App\Services\Catalog\StudioPriority::take($books, $limit);
        if ($books->isEmpty()) return null;
        $notes = DB::table('book_reviews')->whereIn('book_id',$books->pluck('id'))->where('user_id',$actor->id)->where('stars',0)->where('hidden',false)->pluck('body','book_id');
        $queue = [];
        foreach ($books as $book) {
            $steps = self::missing($book, $notes[$book->id] ?? '');
            if (!$steps) {
                self::publish($book->id);
                continue;
            }
            $queue[] = ['id'=>$book->id,'status'=>'DRAFT','stages'=>$steps];
        }
        if (!$queue) return null;
        $command = (string) Str::uuid();
        $config = ['name'=>'آماده‌سازی خودکار','scope'=>StudioCatalogCommandController::SCOPE,'textBatch'=>true,
            'automatic'=>true,'listInStore'=>true,'profileId'=>$actor->id,'stages'=>[...self::STAGES,self::NOTE],
            'queue'=>$queue,'total'=>count($queue)];
        DB::table('studio_commands')->insert(['id'=>$command,'configuration'=>json_encode($config,JSON_THROW_ON_ERROR),
            'created_at'=>now(),'updated_at'=>now()]);
        return self::claim($command, $token, $instance)[0] ?? null;
    }

    // The scheduler already holds its credit lock. One batch occupies one worker slot.
    public static function claim(string $command, string $token, string $instance): array
    {
        $row = DB::table('studio_commands')->where('id', $command)->lockForUpdate()->first();
        if (!$row || $row->paused) return [];
        $config = json_decode($row->configuration, true, flags: JSON_THROW_ON_ERROR);
        if (empty($config['textBatch']) || $config['scope'] !== StudioCatalogCommandController::SCOPE
            || array_diff($config['stages'], [...self::STAGES,self::NOTE])) return [];
        $ids = array_diff(array_column($config['queue'], 'id'), $config['failed'] ?? []);
        if (!$ids) return [];
        $books = StudioCatalogCommandController::eligible()->whereIn('id', $ids)->orderBy('id')
            ->limit(500)->lockForUpdate()->get()->keyBy('id');
        $busy = DB::table('studio_book_work')->whereIn('book_id', $ids)->where('lease_until', '>', now())
            ->lockForUpdate()->pluck('book_id')->flip();
        $lease = (string) Str::uuid();
        $until = now()->addHours(48);
        $rows = $items = $skip = [];
        foreach ($config['queue'] as $entry) {
            $id = $entry['id'];
            if (isset($busy[$id]) || in_array($id, $config['failed'] ?? [], true)) continue;
            $book = $books->get($id);
            if (!$book || $book->status !== $entry['status'] || !($item = self::item($book, $entry))) {
                $skip[] = $id;
                continue;
            }
            $items[] = $item;
            $config['sourceHashes'][$id] = self::sourceHash($book);
            $rows[] = ['studio_instance'=>$instance, 'auto_kind'=>'text', 'required_stages'=>null, 'book_id' => $id, 'studio_command_id' => $command, 'lease_id' => $lease,
                'token_id' => $token, 'target_edition' => 0, 'target_cover_revision' => 0,
                'preparation_language' => null, 'lease_until' => $until];
        }
        if ($skip) {
            $config['skipped'] = ($config['skipped'] ?? 0) + count($skip);
            $config['queue'] = array_values(array_filter($config['queue'], fn ($e) => !in_array($e['id'], $skip, true)));
        }
        if ($skip || $rows) DB::table('studio_commands')->where('id', $command)->update(['configuration' => json_encode($config, JSON_THROW_ON_ERROR)]);
        if (!$rows) return [];
        foreach (array_chunk($rows, 100) as $chunk) DB::table('studio_book_work')->upsert($chunk, ['book_id']);
        return [self::task($command, $lease, $until->toISOString(), $items)];
    }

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
        // Hash only original catalog facts because earlier stages update localized output.
        return hash('sha256', json_encode([
            'id'=>$book->id, 'title'=>$book->title, 'author'=>$book->author,
            'language'=>$book->language, 'description'=>$book->description,
            'gutenbergId'=>(int)$book->gutenberg_id,
        ], JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
    }
    private static function item(object $book, array $entry): ?array
    {
        $book->categorized = $book->poster = false;
        $stages = $entry['stages'];
        if (!$stages) return null;
        return ['id' => $book->id, 'title' => $book->title, 'author' => $book->author,
            'existing'=>self::existing($book), 'source' => mb_substr(strip_tags($book->description ?? ''), 0, 600), 'stages' => $stages];
    }

    public static function resume(object $lease, string $token, bool $capable): ?array
    {
        if (!$lease->studio_command_id) return null;
        $row = DB::table('studio_commands')->find($lease->studio_command_id);
        if (!$row) return null;
        $config = json_decode($row->configuration, true, flags: JSON_THROW_ON_ERROR);
        if (empty($config['textBatch'])) return null;
        if (!$capable || $row->paused) return [];
        $ids = DB::table('studio_book_work')->where('studio_command_id', $row->id)->where('token_id', $token)
            ->where('lease_id', $lease->lease_id)->where('lease_until', '>', now())->pluck('book_id');
        $books = StudioCatalogCommandController::eligible()->whereIn('id', $ids)->get()->keyBy('id');
        $items = [];
        foreach ($config['queue'] as $entry) {
            $book = $books->get($entry['id']);
            if ($book && $book->status === $entry['status'] && ($item = self::item($book, $entry))) $items[] = $item;
        }
        return $items ? self::task($row->id, $lease->lease_id, $lease->lease_until, $items) : [];
    }

    private static function task(string $command, string $lease, string $expiry, array $items): array
    {
        return ['type' => 'TEXT_BATCH', 'id' => $lease, 'commandId' => $command,
            'targetLanguage' => 'fa', 'expiresAt' => $expiry, 'stageSignatures' => true,
            'book' => ['id' => $command, 'title' => 'متن فارسی · '.count($items).' کتاب'],
            'stages' => array_values(array_intersect([...self::STAGES,self::NOTE], array_merge(...array_column($items, 'stages')))),
            'metadataContext' => ['items' => $items]];
    }

    public function __invoke(Request $request, StudioStageResultController $results)
    {
        $token = $request->attributes->get('developer_token_id');
        abort_unless(is_string($token), 403);
        $data = $request->validate([
            'commandId' => 'required|uuid', 'lease' => 'required|uuid',
            'items' => 'present|array|max:500', 'models' => 'present|array:TRANSLATE_TITLE,TRANSLATE_AUTHOR,WRITE_STORE_DESCRIPTION,BOOK_NOTE',
            'models.*.version' => 'required|integer|between:1,2147483647',
            'models.*.language' => 'required|in:fa',
            'models.*.model' => 'required|string|max:200', 'models.*.provider' => ['required','regex:/^[a-z0-9_-]{1,48}$/D'],
        ]);
        return DB::transaction(function () use ($token, $data, $results) {
            $command = DB::table('studio_commands')->where('id', $data['commandId'])->lockForUpdate()->first();
            abort_unless($command, 409);
            $config = json_decode($command->configuration, true, flags: JSON_THROW_ON_ERROR);
            abort_unless(!empty($config['textBatch']) && empty($config['cancelled']), 409);
            $lease = $data['lease'];
            $key = hash('sha256', $token.'|'.$lease);
            if (isset($config['batches'][$key])) return response()->json($config['batches'][$key]);
            $work = DB::table('studio_book_work')->where('studio_command_id', $command->id)
                ->where('lease_id', $lease)->where('token_id', $token)->where('target_edition', 0)->where('lease_until', '>', now());
            $ids = (clone $work)->pluck('book_id');
            abort_if($ids->isEmpty() || array_diff(array_keys($data['items']), $ids->all()), 409);
            $books = StudioCatalogCommandController::eligible()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            abort_unless((clone $work)->lockForUpdate()->get()->count() === $ids->count(), 409);
            $entries = array_column($config['queue'], null, 'id');
            $success = $failed = $rejections = [];
            foreach ($ids as $id) {
                $entry = $entries[$id] ?? null;
                $source = $books->get($id);
                $values = $data['items'][$id] ?? [];
                $reason = match (true) {
                    !$entry || !$source || $source->status !== $entry['status'] => 'status',
                    ($config['sourceHashes'][$id] ?? null) !== self::sourceHash($source) => 'source',
                    !($item = self::item($source, $entry)) => 'stages',
                    default => null,
                };
                if (!$reason) foreach ($item['stages'] as $step) {
                    if (!$this->valid(array_replace($item,['stages'=>[$step]]), $values, $data['models'], $lease, $source)) {
                        $reason = $step;
                        break;
                    }
                }
                if ($reason) {
                    $rejections[] = $reason;
                    $failed[] = $id;
                    continue;
                }
                $book = (new Book)->newFromBuilder((array) $source);
                $note = DB::table('book_reviews')->where('book_id',$id)->where('user_id',$config['profileId'])
                    ->lockForUpdate()->first();
                if (($note && ($note->hidden || $note->stars != 0)) ||
                    array_diff(self::missing($source,$note->body ?? ''),$item['stages'])) {
                    $rejections[] = 'note_conflict_or_missing_stage';
                    $failed[] = $id;
                    continue;
                }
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
                        'algorithm' => Panel\StudioCommandController::standardAlgorithm($stage,(int)$data['models'][$stage]['version']),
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
                $success[$id] = true;
                unset($config['sourceHashes'][$id]);
            }
            if ($failed) (clone $work)->whereIn('book_id',$failed)->update(['retry_after'=>now()->addHour()]);
            $work->update(['studio_instance'=>null, 'auto_kind'=>null, 'lease_id' => null, 'lease_until' => null, 'token_id' => null, 'studio_command_id' => null]);
            $config['queue'] = array_values(array_filter($config['queue'], fn ($e) => !isset($success[$e['id']])));
            $config['failed'] = array_values(array_unique(array_merge($config['failed'] ?? [], $failed)));
            $reply = ['completed' => count($success), 'failed' => count($failed), 'rejections'=>array_count_values($rejections)];
            $config['batches'][$key] = $reply;
            DB::table('studio_commands')->where('id', $command->id)->update(['completed' => $command->completed + count($success),
                'configuration' => json_encode($config, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            return response()->json($reply);
        }, 3);
    }

    private function signedInLease(object $book, string $stage, string $text, string $lease): bool
    {
        $field = match ($stage) {
            'TRANSLATE_TITLE' => 'titles',
            'TRANSLATE_AUTHOR' => 'authors',
            'WRITE_STORE_DESCRIPTION' => 'descriptions',
            default => null,
        };
        if ($field === null) return false;
        foreach (json_decode($book->studio_process_signatures ?? '{}', true) ?? [] as $receipt) {
            if (($receipt['lease'] ?? '') === $lease && ($receipt['stage'] ?? '') === $stage
                && ($receipt['language'] ?? '') === 'fa' && (int)($receipt['edition'] ?? -1) === 0
                && ($receipt['files'][$field] ?? '') === hash('sha256', trim($text))) return true;
        }
        return false;
    }
    private function valid(array $item, mixed $values, array $models, string $lease, object $book): bool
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
