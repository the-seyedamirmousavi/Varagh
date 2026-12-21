<?php

namespace Tests\Feature;

use Tests\Session;
use Tests\TestCase;

/** The pre-existing contract of docs/api-contract.yaml: library sync, sessions, stats, profile, social. */
class ActivityTest extends TestCase
{
    private function addToLibrary(Session $s, string $title, string $status, string $author = 'Some Author'): array
    {
        return $this->postJson('/v1/library', ['bookMeta' => ['title' => $title, 'author' => $author, 'pageCount' => 200], 'status' => $status], $this->h($s))
            ->assertOk()->json();
    }

    public function test_public_highlight_replies_are_scoped_to_the_same_edition_and_page(): void
    {
        $admin = $this->registerAdmin();
        $reader = $this->register();
        $friend = $this->register();
        $book = $this->publishedBook($admin, self::unique('Shared notes'), 1000, self::samplePdf(512), 0);
        $url = "/v1/books/{$book['id']}/highlights";
        $edition = str_repeat('a', 64);
        $note = $this->postJson($url, ['page' => 0, 'edition' => $edition, 'body' => 'A good opening',
            'rects' => [[.1, .2, .9, .3]]], $this->h($reader))->assertOk()->json('0.id');
        $reply = ['page' => 0, 'edition' => $edition, 'body' => 'I agree', 'parentId' => $note];
        $this->postJson($url, $reply, $this->h($friend))->assertOk()->assertJsonPath('0.replies.0.body', 'I agree');
        $this->postJson($url, array_replace($reply, ['page' => 1]), $this->h($friend))->assertNotFound();
        $this->getJson($url.'?page=0&edition='.str_repeat('b', 64), $this->h($friend))->assertOk()->assertExactJson([]);
    }

    public function test_public_reading_shelf_shows_published_catalog_books_only(): void
    {
        $reader = $this->register();
        \App\Models\User::whereKey($reader->userId)->update(['username' => 'readingshelf', 'is_public' => true]);
        $public = $this->addToLibrary($reader, self::unique('Print catalogue'), 'READING');
        $digital = $this->addToLibrary($reader, self::unique('Digital catalogue'), 'READING');
        $this->addToLibrary($reader, self::unique('Private import'), 'READING');
        \App\Models\Book::whereKey($public['book']['id'])->update(['origin' => 'CATALOG', 'status' => 'PUBLISHED']);
        \App\Models\Book::whereKey($digital['book']['id'])->update(['origin' => 'CATALOG', 'status' => 'PUBLISHED', 'has_pdf' => true]);
        $this->patchJson("/v1/library/{$public['id']}", ['progressPercent' => 0.35], $this->h($reader))->assertOk();

        $this->getJson('/v1/users/readingshelf')->assertOk()
            ->assertJsonCount(2, 'readingBooks')
            ->assertJsonFragment(['id' => $public['book']['id']])
            ->assertJsonFragment(['id' => $digital['book']['id']])
            ->assertJsonFragment(['readingProgress' => 0.35])
            ->assertJsonMissingPath('currentlyReading');
    }

    public function test_coreading_only_shares_progress_after_invitation_acceptance(): void
    {
        $owner = $this->register();
        $guest = $this->register();
        $outsider = $this->register();
        $title = self::unique('Coreading');
        $entry = $this->addToLibrary($owner, $title, 'READING');
        $guestEntry = $this->addToLibrary($guest, $title, 'READING');
        \App\Models\User::whereKey($guest->userId)->update(['username' => 'coreadingguest', 'is_public' => true]);
        $this->patchJson("/v1/library/{$guestEntry['id']}", ['progressPercent' => 0.8], $this->h($guest))->assertOk();
        $url = "/v1/books/{$entry['book']['id']}/coreading";
        $group = $this->postJson($url, ['action' => 'create', 'name' => 'Friends', 'days' => 14, 'username' => 'coreadingguest'], $this->h($owner))
            ->assertOk()->assertJsonCount(1, 'groups.0.members')->json('groups.0.id');
        $this->getJson($url, $this->h($guest))->assertOk()->assertJsonPath('invites.0.id', $group)->assertJsonCount(0, 'groups');
        $this->postJson($url, ['action' => 'accept', 'groupId' => $group], $this->h($outsider))->assertNotFound();
        $this->postJson($url, ['action' => 'accept', 'groupId' => $group], $this->h($guest))->assertOk()->assertJsonCount(2, 'groups.0.members');
        $members = collect($this->getJson($url, $this->h($owner))->assertOk()->json('groups.0.members'))->keyBy('id');
        $this->assertSame('ahead', $members[$guest->userId]['pace']);
        $this->assertSame('behind', $members[$owner->userId]['pace']);

        $chat = "/v1/coreading/{$group}/messages";
        $message = ['body' => 'What did you think?', 'clientId' => (string) \Illuminate\Support\Str::uuid()];
        $this->getJson($chat, $this->h($outsider))->assertNotFound();
        $this->postJson($chat, $message, $this->h($outsider))->assertNotFound();
        $first = $this->postJson($chat, $message, $this->h($owner))->assertOk()->json('items.0.id');
        $this->postJson($chat, $message, $this->h($owner))->assertOk()->assertJsonCount(1, 'items');
        $this->postJson($chat, ['body' => 'My answer', 'clientId' => (string) \Illuminate\Support\Str::uuid(),
            'replyTo' => $first, 'spoiler' => true], $this->h($guest))->assertOk()
            ->assertJsonPath('items.1.quoted', 'What did you think?')->assertJsonPath('items.1.spoiler', true);
        $this->postJson($url, ['action' => 'leave', 'groupId' => $group], $this->h($guest))->assertOk();
        $this->getJson($chat, $this->h($guest))->assertNotFound();
    }

    public function test_library_entries_are_idempotent_patchable_and_private(): void
    {
        $alice = $this->register();
        $bob = $this->register();
        $title = self::unique('Shelf');
        $entry = $this->addToLibrary($alice, $title, 'WANT_TO_READ');
        $this->assertSame($title, $entry['book']['title']);
        $this->assertSame('WANT_TO_READ', $entry['status']);
        // Adding the same book again returns the existing entry; the same title by another reader shares the catalog book.
        $this->assertSame($entry['id'], $this->addToLibrary($alice, $title, 'READING')['id']);
        $bobEntry = $this->addToLibrary($bob, strtoupper($title), 'READING');
        $this->assertSame($entry['book']['id'], $bobEntry['book']['id']);
        $this->assertNotSame($entry['id'], $bobEntry['id']);

        $id = $entry['id'];
        $patched = $this->patchJson("/v1/library/$id", ['status' => 'READING', 'rating' => 4, 'progressPercent' => 0.25, 'currentPage' => 50], $this->h($alice))->assertOk()->json();
        $this->assertSame('READING', $patched['status']);
        $this->assertSame(4, $patched['rating']);
        $this->assertSame(50, $patched['currentPage']);
        // Only sent fields change; null clears the rating.
        $cleared = $this->patchJson("/v1/library/$id", ['rating' => null], $this->h($alice))->json();
        $this->assertArrayNotHasKey('rating', $cleared);
        $this->assertSame(50, $cleared['currentPage']);
        $this->patchJson("/v1/library/$id", ['rating' => 9], $this->h($alice))->assertStatus(422);
        $this->patchJson("/v1/library/$id", ['progressPercent' => 1.5], $this->h($alice))->assertStatus(422);

        // Bob cannot touch Alice's entry (it is "not found" for him), and each list holds only its owner's entries.
        $this->patchJson("/v1/library/$id", ['rating' => 1], $this->h($bob))->assertNotFound();
        $this->deleteJson("/v1/library/$id", [], $this->h($bob))->assertNotFound();
        $this->assertCount(1, $this->getJson('/v1/library', $this->h($alice))->json());
        $this->assertSame($bobEntry['id'], $this->getJson('/v1/library', $this->h($bob))->json('0.id'));

        $this->deleteJson("/v1/library/$id", [], $this->h($alice))->assertNoContent();
        $this->assertSame([], $this->getJson('/v1/library', $this->h($alice))->json());
        $this->getJson('/v1/library')->assertUnauthorized();
    }

    public function test_a_library_entry_does_not_grant_content_access(): void
    {
        $admin = $this->registerAdmin();
        $reader = $this->register();
        $book = $this->publishedBook($admin, self::unique('Shelved'), 1000, self::samplePdf(512), 0);
        // Putting a store book on the shelf by title matches the store book, but gives no entitlement.
        $entry = $this->addToLibrary($reader, $book['title'], 'READING', $book['author']);
        $this->assertSame($book['id'], $entry['book']['id']);
        $this->getJson("/v1/books/{$book['id']}/content", $this->h($reader))->assertForbidden();
    }

    public function test_sessions_are_idempotent_and_feed_stats(): void
    {
        $reader = $this->register();
        $bookId = $this->addToLibrary($reader, self::unique('Stats'), 'READING')['book']['id'];
        $start = (int) ((microtime(true) - 3600) * 1000);
        $batch = [
            ['bookId' => $bookId, 'startedAt' => $start, 'endedAt' => $start + 600000, 'pagesRead' => 12],
            ['bookId' => $bookId, 'startedAt' => $start - 86400000, 'endedAt' => $start - 86400000 + 1200000, 'pagesRead' => 8],
        ];
        for ($i = 0; $i < 2; $i++) { // uploading the same batch twice must not double count
            $this->postJson('/v1/sessions', $batch, $this->h($reader))->assertNoContent();
        }
        $stats = $this->getJson('/v1/me/stats', $this->h($reader))->assertOk()->json();
        $this->assertSame(20, $stats['totalPagesRead']);
        $overlap = array_replace($batch[0], ['startedAt' => $start + 60000]);
        $this->postJson('/v1/sessions', [$overlap], $this->h($reader))->assertNoContent();
        $this->getJson('/v1/me/stats', $this->h($reader))->assertOk()->assertJsonPath('totalMinutesRead', 30);
        $this->assertSame(30, $stats['totalMinutesRead']);
        $this->assertSame(2, $stats['currentStreakDays']);
        $this->assertSame(0, $stats['totalBooksFinished']);

        $this->postJson('/v1/sessions', [['bookId' => $bookId, 'startedAt' => 2000, 'endedAt' => 1000, 'pagesRead' => 1]], $this->h($reader))->assertStatus(422);
        $this->postJson('/v1/sessions', [['bookId' => (string) \Illuminate\Support\Str::uuid(), 'startedAt' => 1000, 'endedAt' => 2000, 'pagesRead' => 1]], $this->h($reader))->assertNotFound();
    }

    public function test_profile_updates_avatar_and_username_rules(): void
    {
        $user = $this->register();
        $other = $this->register();
        $me = $this->patchJson('/v1/me', ['displayName' => 'سارا', 'bio' => 'کتاب‌خوان', 'isPublic' => true], $this->h($user))->assertOk()->json();
        $this->patchJson('/v1/me', ['bio' => ''], $this->h($user))->assertOk()->assertJsonPath('bio', '');
        $this->patchJson('/v1/me', ['bio' => 'کتاب‌خوان'], $this->h($user))->assertOk()->assertJsonPath('bio', 'کتاب‌خوان');
        $this->assertSame('سارا', $me['displayName']);
        $this->assertTrue($me['isPublic']);
        // Usernames are unique case-insensitively and validated.
        $otherName = $this->getJson('/v1/me', $this->h($other))->json('username');
        $this->patchJson('/v1/me', ['username' => $otherName], $this->h($user))->assertStatus(409);
        $this->patchJson('/v1/me', ['username' => strtoupper($otherName)], $this->h($user))->assertStatus(422);
        $this->patchJson('/v1/me', ['username' => 'no spaces!'], $this->h($user))->assertStatus(422);
        $this->patchJson('/v1/me', ['bio' => str_repeat('x', 161)], $this->h($user))->assertStatus(422);

        // Avatar: only real JPEG/PNG images are accepted.
        $this->post('/v1/me/avatar', ['avatar' => self::file('a.png', self::samplePng())], $this->h($user, ['Accept' => 'application/json']))
            ->assertOk()->assertJsonStructure(['avatarUrl']);
        $this->post('/v1/me/avatar', ['avatar' => self::file('a.png', self::samplePdf(64))], $this->h($user, ['Accept' => 'application/json']))->assertStatus(422);
        $this->get("/v1/users/{$user->userId}/avatar")->assertOk(); // public profile
        // There is no private profile: an older app asking for one changes nothing.
        $this->assertTrue($this->patchJson('/v1/me', ['isPublic' => false], $this->h($user))->assertOk()->json('isPublic'));
        $this->get("/v1/users/{$user->userId}/avatar")->assertOk();
    }

    public function test_book_readers_are_sorted_by_time_without_double_counting_overlaps(): void
    {
        $shorter = $this->register();
        $longer = $this->register();
        $viewer = $this->register();
        $db = \Illuminate\Support\Facades\DB::class;
        $db::table('users')->whereIn('id', [$shorter->userId, $longer->userId])->update(['is_public' => true]);
        $bookId = $this->addToLibrary($shorter, self::unique('Reading time'), 'READING')['book']['id'];
        $now = now('UTC');
        $db::table('library_entries')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(), 'user_id' => $longer->userId,
            'book_id' => $bookId, 'status' => 'FINISHED', 'created_at' => $now, 'updated_at' => $now,
        ]);
        foreach ([[$shorter, 0, 10], [$shorter, 2, 9], [$longer, 0, 12]] as [$reader, $start, $end]) {
            $db::table('reading_sessions')->insert([
                'id' => (string) \Illuminate\Support\Str::uuid(), 'user_id' => $reader->userId, 'book_id' => $bookId,
                'started_at' => $now->copy()->subHour()->addMinutes($start),
                'ended_at' => $now->copy()->subHour()->addMinutes($end), 'pages_read' => 1,
            ]);
        }
        $this->getJson("/v1/books/$bookId/readers", $this->h($viewer))->assertOk()
            ->assertJsonPath('0.id', $longer->userId)->assertJsonPath('1.id', $shorter->userId);
    }

    public function test_follows_feed_and_privacy(): void
    {
        $alice = $this->register();
        $bob = $this->register();
        $carol = $this->register();
        $aliceName = $this->getJson('/v1/me', $this->h($alice))->json('username');

        // Every profile is public from the start.
        $this->assertTrue($this->getJson('/v1/me', $this->h($alice))->json('isPublic'));
        $this->patchJson('/v1/me', ['displayName' => 'Alice'], $this->h($alice))->assertOk();
        $this->assertFalse($this->getJson("/v1/users/$aliceName", $this->h($bob))->assertOk()->json('isFollowedByMe'));

        $this->postJson("/v1/users/{$alice->userId}/follow", [], $this->h($bob))->assertNoContent();
        $this->postJson("/v1/users/{$alice->userId}/follow", [], $this->h($bob))->assertNoContent(); // idempotent
        $this->postJson("/v1/users/{$bob->userId}/follow", [], $this->h($bob))->assertStatus(422);
        $this->assertTrue($this->getJson("/v1/users/$aliceName", $this->h($bob))->json('isFollowedByMe'));

        // Alice's activity reaches Bob's feed, but not Carol's (she follows nobody).
        $title = self::unique('Feed');
        $entry = $this->addToLibrary($alice, $title, 'WANT_TO_READ');
        $this->patchJson("/v1/library/{$entry['id']}", ['status' => 'READING'], $this->h($alice))->assertOk();
        $this->patchJson("/v1/library/{$entry['id']}", ['status' => 'FINISHED'], $this->h($alice))->assertOk();
        $feed = $this->getJson('/v1/feed', $this->h($bob))->assertOk()->json();
        $this->assertCount(2, $feed['items']);
        $this->assertSame('FINISHED', $feed['items'][0]['type']);
        $this->assertSame('STARTED', $feed['items'][1]['type']);
        $this->assertSame($title, $feed['items'][0]['book']['title']);
        $this->assertSame($aliceName, $feed['items'][0]['reader']['username']);
        $this->assertSame([], $this->getJson('/v1/feed', $this->h($carol))->json('items'));

        // The feed is keyset-paginated.
        for ($i = 0; $i < 24; $i++) {
            $this->addToLibrary($alice, "$title n$i", 'READING');
        }
        $page1 = $this->getJson('/v1/feed', $this->h($bob))->json();
        $this->assertCount(20, $page1['items']);
        $page2 = $this->getJson('/v1/feed?cursor='.rawurlencode($page1['nextCursor']), $this->h($bob))->json();
        $this->assertCount(6, $page2['items']);
        $this->assertArrayNotHasKey('nextCursor', $page2);
        $this->assertSame([], array_intersect(array_column($page1['items'], 'id'), array_column($page2['items'], 'id')));
        $this->getJson('/v1/feed?cursor=garbage!', $this->h($bob))->assertStatus(422);

        // Readers of a book: public readers only.
        $readers = $this->getJson("/v1/books/{$entry['book']['id']}/readers", $this->h($bob))->json();
        $this->assertCount(1, $readers);
        $this->assertSame($aliceName, $readers[0]['username']);

        // Asking to go private changes nothing; unfollow works.
        $this->patchJson('/v1/me', ['isPublic' => false], $this->h($alice))->assertOk();
        $this->assertNotSame([], $this->getJson('/v1/feed', $this->h($bob))->json('items'));
        $this->deleteJson("/v1/users/{$alice->userId}/follow", [], $this->h($bob))->assertNoContent();
        $this->deleteJson("/v1/users/{$alice->userId}/follow", [], $this->h($bob))->assertNoContent();
    }
}
