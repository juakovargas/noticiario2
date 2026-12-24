<?php

namespace App\Jobs;

use App\Models\BulletinPromptRun;
use App\Services\Pipelines\BulletinPromptRunPipeline;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Writes one of the additional languages of a bulletin, apart from the main one so that
 * a problem with a language never stops the others.
 */
class RunBulletinLanguageJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    private const LONGEST_WAIT_SECONDS = 900;

    public int $tries = 5;

    public int $timeout = 900;

    public int $uniqueFor = 7200;

    public function __construct(
        public readonly int $promptRunId,
        public readonly bool $generateMetadata,
        public readonly bool $extractSources,
    ) {}

    public function uniqueId(): string
    {
        return (string) $this->promptRunId;
    }

    public function handle(BulletinPromptRunPipeline $pipeline): void
    {
        $run = BulletinPromptRun::query()->find($this->promptRunId);

        if (! $run || $run->script_id) {
            return;
        }

        $summary = $pipeline->run($run, null, [
            'allow_ai_call' => true,
            'generate_metadata' => $this->generateMetadata,
            'extract_sources' => $this->extractSources,
        ]);

        // Free AI plans allow few requests per minute, and the main language has just used one.
        if ($run->fresh()->pipeline_status === 'waiting_rate_limit') {
            $wait = (int) data_get($summary, 'pipeline_metadata.retry_after_seconds', 60);
            $this->release(min(self::LONGEST_WAIT_SECONDS, max(5, $wait)));
        }
    }
}
