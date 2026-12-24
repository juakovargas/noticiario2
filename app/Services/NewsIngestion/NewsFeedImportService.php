<?php

namespace App\Services\NewsIngestion;

use App\Models\NewsSource;
use Throwable;

class NewsFeedImportService
{
    public function __construct(
        private readonly RssFeedReader $feedReader,
        private readonly NewsItemImporter $importer,
    ) {
    }

    /**
     * Import what is new in every active feed. A feed that fails does not stop the others.
     *
     * @return array{sources: int, imported: int, duplicates: int, failed_sources: array<int, string>}
     */
    public function importActiveFeeds(int $limitPerFeed = 30): array
    {
        $summary = ['sources' => 0, 'imported' => 0, 'duplicates' => 0, 'failed_sources' => []];

        $sources = NewsSource::query()
            ->where('is_active', true)
            ->where('is_demo', false)
            ->where('type', 'rss')
            ->whereNotNull('feed_url')
            ->where('feed_url', '!=', '')
            ->get();

        foreach ($sources as $source) {
            $summary['sources']++;

            try {
                $items = $this->feedReader->preview((string) $source->feed_url, $limitPerFeed);
            } catch (Throwable $exception) {
                report($exception);
                $items = [];
            }

            if ($items === []) {
                $summary['failed_sources'][] = $source->name;
                $source->update(['last_checked_at' => now()]);

                continue;
            }

            $result = $this->importer->importSelected($source, $items, array_keys($items));
            $summary['imported'] += $result['imported'];
            $summary['duplicates'] += $result['skipped_duplicates'];

            $source->update([
                'last_checked_at' => now(),
                'last_imported_at' => $result['imported'] > 0 ? now() : $source->last_imported_at,
            ]);
        }

        return $summary;
    }
}
