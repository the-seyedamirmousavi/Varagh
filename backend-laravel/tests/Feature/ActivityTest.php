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
        $this->patchJson('/v1/me', ['isPublic' => false], $this->h($user))->assertOk();
        $this->get("/v1/users/{$user->userId}/avatar")->assertNotFound(); // private again
    }

    public function test_follows_feed_and_privacy(): void
    {
        $alice = $this->register();
        $bob = $this->register();
        $carol = $this->register();
        $aliceName = $this->getJson('/v1/me', $this->h($alice))->json('username');

        // A private profile is invisible and cannot be followed.
        $this->getJson("/v1/users/$aliceName", $this->h($bob))->assertNotFound();
        $this->postJson("/v1/users/{$alice->userId}/follow", [], $this->h($bob))->assertNotFound();

        $this->patchJson('/v1/me', ['isPublic' => true, 'displayName' => 'Alice'], $this->h($alice))->assertOk();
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

        // Going private again hides her from feed and profile, and unfollow works.
        $this->patchJson('/v1/me', ['isPublic' => false], $this->h($alice))->assertOk();
        $this->assertSame([], $this->getJson('/v1/feed', $this->h($bob))->json('items'));
        $this->deleteJson("/v1/users/{$alice->userId}/follow", [], $this->h($bob))->assertNoContent();
        $this->deleteJson("/v1/users/{$alice->userId}/follow", [], $this->h($bob))->assertNoContent();
    }
}
