<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Admin\BookImporter;
use Illuminate\Console\Command;

/**
 * Adds every PDF in a folder to the catalog as a book (title, author and page count read from the file; a cover
 * next to it is picked up). Safe to run again: files already in the catalog are skipped.
 */
class ImportFolder extends Command
{
    protected $signature = 'varagh:import-folder {path : folder with PDF files}
        {--gold : for gold members only (default: free for everyone)}
        {--publish : publish the books right away}
        {--category=* : category slug (repeatable)}
        {--author= : author to use when the PDF does not name one}';

    protected $description = 'Add all PDFs of a folder to the catalog';

    public function handle(BookImporter $importer): int
    {
        $admin = User::where('roles', 'like', '%ADMIN%')->orderBy('created_at')->value('id');
        if ($admin === null) {
            $this->error('Create an administrator first: php artisan varagh:bootstrap-admin');

            return self::FAILURE;
        }
        $results = $importer->importDirectory($admin, (string) $this->argument('path'), [
            'access' => $this->option('gold') ? 'GOLD' : 'FREE', 'publish' => (bool) $this->option('publish'),
            'categories' => (array) $this->option('category'), 'author' => $this->option('author') ?: null,
        ]);
        $counts = ['created' => 0, 'skipped' => 0, 'failed' => 0];
        foreach ($results as $r) {
            $counts[$r['status']]++;
            $this->line(sprintf('%-8s %s%s', $r['status'], $r['file'], $r['message'] ? " ({$r['message']})" : ''));
        }
        $this->info("created {$counts['created']}, skipped {$counts['skipped']}, failed {$counts['failed']}");

        return $counts['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
