<?php

namespace Tests\Feature;

use App\Support\AutoMigrate;
use App\Support\SetupException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** A host that is not ready explains itself in words instead of an anonymous 500. */
class SetupProblemTest extends TestCase
{
    private function fromMessage(string $message, bool $migrating = false): string
    {
        return SetupException::fromDatabase(new \PDOException($message), $migrating)->getMessage();
    }

    public function test_database_failures_are_explained_without_leaking_secrets(): void
    {
        $this->assertStringContainsString('DB_USERNAME', $this->fromMessage("SQLSTATE[HY000] [1045] Access denied for user 'secretuser'@'localhost' (using password: YES)"));
        $this->assertStringContainsString('DB_DATABASE', $this->fromMessage("SQLSTATE[HY000] [1049] Unknown database 'acct_varagh'"));
        $this->assertStringContainsString('DB_HOST=localhost', $this->fromMessage('SQLSTATE[HY000] [2002] Connection refused'));
        $this->assertStringContainsString('pdo_mysql', $this->fromMessage('could not find driver'));
        $this->assertStringContainsString('CREATE', $this->fromMessage("SQLSTATE[42000]: [1142] CREATE command denied to user 'x'@'localhost' for table 'books'", true));
        $this->assertStringContainsString('MariaDB 10.3', $this->fromMessage('SQLSTATE[42000]: Syntax error or access violation: 1071 Specified key was too long', true));
        $this->assertStringContainsString('laravel.log', $this->fromMessage('something odd'));

        foreach (["Access denied for user 'secretuser'@'localhost' (using password: YES)", "Unknown database 'acct_varagh'"] as $raw) {
            $shown = $this->fromMessage("SQLSTATE[HY000] [1045] $raw");
            $this->assertStringNotContainsString('secretuser', $shown);
            $this->assertStringNotContainsString('acct_varagh', $shown);
        }
        // a failed migration shows what failed (no credentials are ever in a migration error)
        $this->assertStringContainsString('ساخت جدول', $this->fromMessage('SQLSTATE[42S01]: Base table or view already exists: 1050 Table books already exists', true));
    }

    public function test_the_wrapped_query_exception_is_unwrapped(): void
    {
        $e = new QueryException('mysql', 'select 1', [], new \PDOException('SQLSTATE[HY000] [1045] Access denied for user'));
        $this->assertStringContainsString('DB_PASSWORD', SetupException::fromDatabase($e)->getMessage());
    }

    public function test_an_unreachable_database_stops_the_boot_with_a_clear_message(): void
    {
        config(['database.connections.broken' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => '1', 'database' => 'nothing',
            'username' => 'nobody', 'password' => 'x', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci']]);
        $this->expectException(SetupException::class);
        $this->expectExceptionMessageMatches('/DB_HOST|DB_USERNAME|pdo_mysql/');
        AutoMigrate::checkEnvironment('broken');
    }

    public function test_it_is_shown_as_json_for_the_api_and_as_a_page_in_a_browser(): void
    {
        Route::get('/v1/_setup-problem', fn () => throw SetupException::noDatabaseConfigured());
        Route::get('/_setup-problem', fn () => throw SetupException::storageNotWritable('storage/logs'));

        $this->getJson('/v1/_setup-problem')->assertStatus(503)->assertJsonPath('code', 'SETUP_PROBLEM')->assertJsonFragment(['message' => SetupException::noDatabaseConfigured()->getMessage()]);
        $this->get('/_setup-problem')->assertStatus(503)->assertSee('سرور هنوز آماده نیست')->assertSee('storage/logs');
    }
}
