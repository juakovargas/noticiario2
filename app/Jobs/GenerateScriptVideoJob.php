<?php

namespace App\Jobs;

use App\Models\ScriptVideoRender;
use App\Services\Video\ScriptVideoGenerator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

class GenerateScriptVideoJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public int $videoRenderId)
    {
    }

    public function handle(ScriptVideoGenerator $generator): void
    {
        $generator->generate(ScriptVideoRender::query()->findOrFail($this->videoRenderId));
    }

    public function failed(?Throwable $exception): void
    {
        ScriptVideoRender::query()->whereKey($this->videoRenderId)->update([
            'status' => 'failed',
            'error_message' => str((string) $exception?->getMessage())->limit(1000)->value(),
        ]);
    }
}
