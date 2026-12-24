<?php

namespace App\Jobs;

use App\Models\Script;
use App\Services\Video\ScriptMediaProducer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class ProduceScriptMediaJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Retrying could pay for the same audio twice. */
    public int $tries = 1;

    public int $timeout = 900;

    public int $uniqueFor = 960;

    public function __construct(public int $scriptId)
    {
    }

    public function uniqueId(): string
    {
        return (string) $this->scriptId;
    }

    public function handle(ScriptMediaProducer $producer): void
    {
        $script = Script::query()->find($this->scriptId);

        if ($script) {
            $producer->produce($script);
        }
    }
}
