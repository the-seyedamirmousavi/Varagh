<?php

namespace App\Http\Controllers;

use App\Services\AuditService;
use App\Support\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class StudioBookWorkController extends Controller
{
    public function __invoke(Request $request, string $id, AuditService $audit): JsonResponse
    {
        $data = $request->validate([
            'operation' => ['required', 'in:renew,complete,complete-new,release,skip-source,fail'],
            'stage' => ['sometimes', \Illuminate\Validation\Rule::in(array_keys(\App\Http\Controllers\Panel\StudioCommandController::STAGES))],
            'event' => ['sometimes', 'in:started,finished,failed'],
            'worker' => ['sometimes', 'integer', 'between:1,1000'],
            'progress' => ['sometimes', 'array:paragraphs,translation'],
            'lease' => ['required', 'uuid'],
            'edition' => ['required', 'integer', 'min:0', 'max:10000'],
        ]);
        if (isset($data['event'])) {
            abort_unless(isset($data['stage']) && (
                ($data['operation'] === 'renew' && in_array($data['event'], ['started', 'finished'], true))
                || ($data['operation'] === 'fail' && $data['event'] === 'failed')
            ), 422);
        }
        $token = $request->attributes->get('developer_token_id');
        abort_unless($token !== null, 403);
        return DB::transaction(function () use ($id, $data, $token, $audit) {
            abort_unless(DB::table('books')->where('id', $id)->exists(), 404);
            $table = DB::table('studio_book_work');
            $query = $table->where('book_id', $id);
            $work = $query->lockForUpdate()->first();
            if (!$work) return response()->json(['status'=>'lost', 'completedEdition'=>0]);
            $now = now();
            $live = $work->lease_until !== null && $now->lt($work->lease_until);
            $owned = $work->lease_id === $data['lease'] && $work->token_id === $token
                && (int) $work->target_edition === (int) $data['edition'];
            $edition = (int) $work->completed_edition;
            $result = function (string $status) use (&$edition) {
                return response()->json(['status' => $status, 'completedEdition' => $edition]);
            };
            if (! $live || ! $owned) return $result('lost');
            $details = 'lease='.$data['lease'].' edition='.$data['edition'];
            if (isset($data['event'])) {
                $audit->system('STUDIO_STAGE_'.strtoupper($data['event']), 'Book', $id, $details.' stage='.$data['stage']);
            }
            if ($data['operation'] === 'renew') {
                $update = ['lease_until' => $now->copy()->addHours(48)];
                if (isset($data['stage']) && $work->preparation_language !== null) {
                    $order = array_flip(array_keys(\App\Http\Controllers\Panel\StudioCommandController::STAGES));
                    if ($order[$data['stage']] >= ($order[$work->preparation_stage ?? ''] ?? -1)) {
                        $update['preparation_stage'] = $data['stage'];
                        if (isset($data['worker'])) $update['preparation_worker'] = $data['worker'];
                        if (isset($data['progress'])) {
                            $progress = json_encode($data['progress'], JSON_THROW_ON_ERROR);
                            abort_if(strlen($progress) > 16000, 422);
                            $update['preparation_progress'] = $progress;
                        }
                    }
                }
                $query->update($update);
                return $result('acquired');
            }
            if ($data['operation'] === 'skip-source') {
                $query->update(['gutenberg_retry_after' => $now->copy()->addDay()]);
            }
            $completed = in_array($data['operation'], ['complete', 'complete-new'], true);
            if ($work->auto_kind === 'text') abort(409, 'Use the text batch endpoint.');
            if ($completed && in_array($work->auto_kind, ['reader','art'], true)) {
                $language = $work->preparation_language ?? 'fa';
                $required = json_decode($work->required_stages, true, flags: JSON_THROW_ON_ERROR);
                if (in_array('QUALITY_CONTROL', $required, true)) $required = array_values(array_diff($required, ['REPAIR_QUALITY']));
                $receipts = json_decode(DB::table('books')->where('id',$id)->value('studio_process_signatures') ?? '{}',true);
                $signed = [];
                foreach ($receipts as $receipt) {
                    if (($receipt['lease'] ?? '') === $work->lease_id && ($receipt['language'] ?? '') === $language
                        && ($receipt['studio'] ?? '') === $token && ($receipt['edition'] ?? null) === (int)$work->target_edition
                        && !empty($receipt['signature'])) $signed[] = $receipt['stage'];
                }
                abort_if(!$required || array_diff($required,$signed),409,'Missing automatic stage receipts');
                if ($work->auto_kind === 'art') {
                    abort_unless((DB::table('books')->where('id',$id)->where('has_cover',true)->exists()
                        || DB::table('book_editions')->where('book_id',$id)->where('language','fa')
                            ->whereNotNull('storage_key')->whereNotNull('cover_sha256')->exists())
                        && DB::table('book_posters')->where('book_id',$id)->where('language','fa')->exists(),409);
                    $query->update(['art_version'=>1]);
                }
            }
            $configuration = $work->studio_command_id === null ? [] : json_decode(
                DB::table('studio_commands')->where('id', $work->studio_command_id)->value('configuration') ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            if (($configuration['scope'] ?? null) === StudioCatalogCommandController::SCOPE
                && ($completed || $data['operation'] === 'fail')) {
                StudioCatalogCommandController::finish($work->studio_command_id, $id, $completed);
            }
            $standardsOnly = ($configuration['scope'] ?? null) === \App\Http\Controllers\Panel\StudioCommandController::PROCESS_STANDARDS;
            if ($completed && $standardsOnly) {
                $book = DB::table('books')->where('id', $id)->first();
                abort_unless(\App\Http\Controllers\Panel\StudioCommandController::outdatedStages($book, $configuration['standards']) === [],
                    409, 'Selected process standards are incomplete.');
            }
            if ($work->auto_kind === 'art') $standardsOnly = true;
            $privateDraft = $work->preparation_language !== null
                && DB::table('books')->where('id', $id)->where('status', 'DRAFT')->exists();
            if ($completed && $work->preparation_language !== null) {
                $language = $work->preparation_language;
                $ready = DB::table('books')->where('id', $id)->where('status', $privateDraft ? 'DRAFT' : 'PUBLISHED')
                    ->where(fn ($q) => $q->where(fn ($b) => $b->where('language', $language)->where('has_pdf', true))
                        ->orWhereExists(fn ($e) => $e->selectRaw('1')->from('book_editions')->whereColumn('book_id', 'books.id')
                            ->where('language', $language)->whereNotNull('storage_key')))->exists();
                abort_unless($ready, 409);
                $requests = DB::table('book_preparation_requests')
                    ->whereIn('entry_id', DB::table('library_entries')->select('id')->where('book_id', $id))
                    ->where('language', $language)->where('target_edition', $data['edition'])->whereNull('completed_at');
                $book = \App\Models\Book::findOrFail($id);
                $fromEditionZero = ! in_array($language, $book->sourceLanguageCodes(), true)
                    && (clone $requests)->where('from_edition_zero', true)->exists();
                DB::table('book_preparation_releases')->insertOrIgnore([
                    'book_id' => $id, 'language' => $language, 'completed_at' => $now,
                ]);
                if ($fromEditionZero) {
                    // The edition is advanced below, after the remaining completion checks.
                    DB::table('books')->where('id', $id)->update([
                        'access' => 'FREE', 'status' => 'PUBLISHED', 'published_at' => $book->published_at ?? $now,
                        'gold_only_until' => $now->copy()->addDays(\App\Services\Catalog\PreparationAvailability::GOLD_DAYS),
                    ]);
                }
                $requests->update(['completed_at' => $now, 'updated_at' => $now]);
            }
            $target = (int) $data['edition'];
            if ($completed && ! $standardsOnly && $target === 4 && (int) $work->target_cover_revision === 0) {
                abort_unless(DB::table('book_categories')->where('book_id', $id)->exists(), 422,
                    'At least one valid category is required for edition 4.');
            }
            $metadataOnly = ($configuration['stages'] ?? []) === ['ENRICH_METADATA'];
            $legacyArtwork = ($configuration['stages'] ?? []) === \App\Http\Controllers\Panel\StudioCommandController::LEGACY_ARTWORK_METADATA;
            if ($completed && $legacyArtwork) {
                abort_unless(DB::table('books')->where('id', $id)->where('edition_number', $target)->where('has_pdf', true)->exists(), 409);
                $query->update(['legacy_artwork_completed_at' => $now]);
            }
            if ($completed && ! $standardsOnly && ! $metadataOnly && ! $legacyArtwork && (int) $work->target_cover_revision === 0 && $target > $edition) {
                abort_unless($privateDraft || DB::table('books')->where('id', $id)->where('status', 'PUBLISHED')->exists(), 409);
                $edition = $target;
                if (DB::table('versions')->where('number', $target)->exists()) {
                    DB::table('books')->where('id', $id)->where('edition_number', '<', $target)
                        ->update(['edition_number' => $target]);
                }
                $audit->admin(CurrentUser::requireId(),
                    $data['operation'] === 'complete-new' ? 'STUDIO_BOOK_ADDED' : 'STUDIO_EDITION_UPDATED',
                    'Book', $id, 'edition='.$edition);
            }
            $coverRevision = (int) $work->completed_cover_revision;
            $coverBase = (int) $work->completed_cover_base;
            if ($completed && (int) $work->target_cover_revision > 0) {
                abort_unless(DB::table('books')->where('id', $id)->where('status', 'PUBLISHED')
                    ->where('edition_number', $target)->exists(), 409);
                $coverRevision = max($coverBase === $target ? $coverRevision : 0, (int) $work->target_cover_revision);
                $coverBase = $target;
            }
            if ($completed && $work->studio_command_id !== null) {
                DB::table('studio_commands')->where('id', $work->studio_command_id)->increment('completed');
            }
            $query->update(['studio_instance'=>null, 'required_stages'=>null,
                'auto_kind'=>$completed ? null : $work->auto_kind,
                'retry_after'=>$data['operation'] === 'fail' && $work->auto_kind !== 'reader' ? now()->addMinutes(10) : null,
                'preparation_language' => null, 'studio_command_id' => null, 'target_cover_revision' => 0, 'completed_cover_base' => $coverBase, 'completed_cover_revision' => $coverRevision, 'completed_edition' => $edition, 'lease_id' => null, 'token_id' => null,
                'target_edition' => 0, 'lease_until' => null]);
            if ($completed || $data['operation'] === 'fail') {
                $audit->system($completed ? 'STUDIO_TASK_COMPLETED' : 'STUDIO_TASK_FAILED', 'Book', $id, $details);
            }
            return $result($completed ? 'complete' : 'released');
        }, 3);
    }
}




