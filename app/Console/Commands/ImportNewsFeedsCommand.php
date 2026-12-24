<?php

namespace App\Console\Commands;

use App\Services\NewsIngestion\NewsFeedImportService;
use Illuminate\Console\Command;

class ImportNewsFeedsCommand extends Command
{
    protected $signature = 'noticiario:import-news {--limit=30 : Maximum items to read from each feed}';

    protected $description = 'Import new items from every active RSS source.';

    public function handle(NewsFeedImportService $service): int
    {
        $summary = $service->importActiveFeeds((int) $this->option('limit'));

        $this->line('Feeds checked: '.$summary['sources']);
        $this->line('News imported: '.$summary['imported']);
        $this->line('Duplicates skipped: '.$summary['duplicates']);

        foreach ($summary['failed_sources'] as $name) {
            $this->warn('Feed could not be read: '.$name);
        }

        return self::SUCCESS;
    }
}
