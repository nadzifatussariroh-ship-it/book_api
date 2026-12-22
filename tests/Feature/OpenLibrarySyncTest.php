<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\SyncLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OpenLibrarySyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.openlibrary.base_url', 'https://openlibrary.org');
        config()->set('services.openlibrary.timeout', 10);
    }

    public function test_books_crud_endpoints_work(): void
    {
        $create = $this->postJson('/api/books', [
            'title' => 'Laravel Up & Running',
            'author_name' => 'Matt Stauffer',
            'first_publish_year' => 2023,
        ])->assertCreated();

        $bookId = $create->json('data.id');

        $this->getJson('/api/books')
            ->assertOk()
            ->assertJsonFragment(['title' => 'Laravel Up & Running']);

        $this->putJson("/api/books/{$bookId}", [
            'title' => 'Laravel Up & Running (Revised)',
        ])->assertOk()
            ->assertJsonPath('data.title', 'Laravel Up & Running (Revised)');

        $this->deleteJson("/api/books/{$bookId}")
            ->assertNoContent();

        $this->assertDatabaseMissing('books', ['id' => $bookId]);
    }

    public function test_sync_inserts_books_and_records_sync_log(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'openlibrary.org/search.json*' => Http::response([
                'docs' => [
                    [
                        'key' => '/works/OL100W',
                        'title' => 'Mastering Laravel',
                        'author_name' => ['Author One', 'Author Two'],
                        'first_publish_year' => 2022,
                    ],
                    [
                        'key' => '/works/OL200W',
                        'title' => 'Laravel Testing',
                        'author_name' => ['Author Three'],
                        'first_publish_year' => 2024,
                    ],
                ],
            ], 200),
        ]);

        $response = $this->postJson('/api/books/sync', [
            'q' => 'laravel',
            'limit' => 2,
        ])->assertOk();

        $logId = $response->json('log.id');
        $log = SyncLog::findOrFail($logId);

        $this->assertSame('success', $log->status);
        $this->assertSame(2, $log->total_fetched);
        $this->assertSame(2, $log->total_inserted);
        $this->assertSame(0, $log->total_updated);
        $this->assertSame(2, $log->books()->count());

        $this->assertDatabaseHas('books', [
            'external_id' => '/works/OL100W',
            'author_name' => 'Author One, Author Two',
            'sync_log_id' => $logId,
        ]);
    }

    public function test_sync_last_write_wins_conflict_resolution(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'openlibrary.org/search.json*' => Http::response([
                'docs' => [
                    [
                        'key' => '/works/OL999W',
                        'title' => 'Judul Dari Open Library',
                        'author_name' => ['API Author'],
                        'first_publish_year' => 2021,
                    ],
                ],
            ], 200),
        ]);

        $book = Book::create([
            'external_id' => '/works/OL999W',
            'title' => 'Judul Lokal Terbaru',
            'author_name' => 'Local Author',
            'first_publish_year' => 2025,
            'synced_at' => Carbon::parse('2026-06-01T00:00:00Z'),
        ]);

        // Timestamp lebih lama: tidak boleh menimpa data lokal
        $this->postJson('/api/books/sync', [
            'q' => 'laravel',
            'limit' => 1,
            'synced_at' => '2026-01-01T00:00:00Z',
        ])->assertOk()
            ->assertJsonPath('log.total_updated', 0);

        $this->assertSame('Judul Lokal Terbaru', $book->fresh()->title);

        // Timestamp lebih baru: menimpa data lokal (last-write-wins)
        $this->postJson('/api/books/sync', [
            'q' => 'laravel',
            'limit' => 1,
            'synced_at' => '2027-01-01T00:00:00Z',
        ])->assertOk()
            ->assertJsonPath('log.total_updated', 1);

        $this->assertSame('Judul Dari Open Library', $book->fresh()->title);
    }

    public function test_sync_retries_on_http_429_and_succeeds(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'openlibrary.org/search.json*' => Http::sequence()
                ->push(['error' => 'Too Many Requests'], 429, ['Retry-After' => '0'])
                ->push([
                    'docs' => [
                        [
                            'key' => '/works/OL429W',
                            'title' => 'Retry Success Book',
                            'author_name' => ['Tester'],
                            'first_publish_year' => 2024,
                        ],
                    ],
                ], 200),
        ]);

        $this->postJson('/api/books/sync', [
            'q' => 'laravel',
            'limit' => 1,
        ])->assertOk()
            ->assertJsonPath('log.total_inserted', 1)
            ->assertJsonPath('log.status', 'success');

        Http::assertSentCount(2);
    }

    public function test_sync_logs_error_when_rate_limited_permanently(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'openlibrary.org/search.json*' => Http::response(
                'Too Many Requests',
                429,
                ['Retry-After' => '0']
            ),
        ]);

        $response = $this->postJson('/api/books/sync', [
            'q' => 'laravel',
            'limit' => 1,
        ])->assertStatus(429);

        $this->assertSame('failed', $response->json('log.status'));
        $this->assertStringContainsString('HTTP 429', (string) $response->json('log.error_message'));
    }

    public function test_sync_validation_rejects_empty_query(): void
    {
        $this->postJson('/api/books/sync', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['q']);
    }
}