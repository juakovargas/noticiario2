<?php

namespace App\Services\Scheduling;

use App\Jobs\RunBulletinLanguageJob;
use App\Models\EditorialSchedule;
use App\Models\EditorialScheduleRun;
use App\Services\Pipelines\BulletinPromptRunPipeline;
use App\Services\PromptGeneration\BulletinPromptRunService;
use Carbon\Carbon;
use Illuminate\Support\Str;

class EditorialScheduleRunner
{
    /** A slot missed by more than this (server off, for example) is skipped instead of published late. */
    private const MISSED_SLOT_GRACE_HOURS = 6;

    public function __construct(private readonly BulletinPromptRunService $promptRunService, private readonly BulletinPromptRunPipeline $pipelineService)
    {
    }

    public function createDueRuns(?Carbon $now = null, array $options = []): array
    {
        $now ??= now();
        $dryRun = (bool) ($options['dry_run'] ?? false);

        $dueSchedules = EditorialSchedule::query()
            ->with('bulletinType')
            ->where('is_active', true)
            ->whereHas('bulletinType', fn ($query) => $query->where('is_active', true))
            ->when(isset($options['schedule_id']), fn ($q) => $q->whereKey((int) $options['schedule_id']))
            ->whereNotNull('next_run_at')
            ->where('next_run_at', '<=', $now)
            ->orderBy('next_run_at')
            ->limit((int) ($options['limit'] ?? 50))
            ->get();

        $summary = [
            'due_schedules' => $dueSchedules->count(),
            'runs_created' => 0,
            'prompt_runs_created' => 0,
            'prompts_generated' => 0,
            'duplicates_skipped' => 0,
            'skipped_duplicates' => 0,
            'pipelines_completed' => 0,
            'pipelines_failed' => 0,
            'missed_skipped' => 0,
            'failed' => 0,
            'dry_run' => $dryRun,
            'messages' => [],
        ];

        foreach ($dueSchedules as $schedule) {
            $scheduledFor = Carbon::parse($schedule->next_run_at)->utc()->startOfMinute();

            if ($scheduledFor->lessThan($now->copy()->subHours(self::MISSED_SLOT_GRACE_HOURS))) {
                $summary['missed_skipped']++;
                $summary['messages'][] = sprintf('schedule %d skipped missed slot %s', $schedule->id, $scheduledFor->toIso8601String());

                if (! $dryRun) {
                    $this->advance($schedule, $now);
                }

                continue;
            }

            try {
                $run = $this->createRunForSchedule($schedule, $scheduledFor, $options);
                $isDuplicate = $run->wasRecentlyCreated === false && $run->scheduled_for?->equalTo($scheduledFor);

                $summary['runs_created'] += $run->wasRecentlyCreated ? 1 : 0;
                $summary['duplicates_skipped'] += $isDuplicate ? 1 : 0;
                $summary['skipped_duplicates'] = $summary['duplicates_skipped'];
                $summary['prompt_runs_created'] += $run->bulletin_prompt_run_id ? 1 : 0;
                $summary['prompts_generated'] += $run->status === 'prompt_generated' ? 1 : 0;
                $summary['pipelines_completed'] += in_array($run->status, ['script_created', 'completed'], true) ? 1 : 0;
                $summary['pipelines_failed'] += $run->status === 'failed' ? 1 : 0;

                if ($isDuplicate && ! $dryRun) {
                    $this->advance($schedule, $scheduledFor->copy()->addMinute());
                }
            } catch (\Throwable $e) {
                $summary['failed']++;
                $summary['messages'][] = sprintf('schedule %d failed: %s', $schedule->id, $e->getMessage());
                report($e);

                // Move on to the next slot: retrying every minute could repeat paid AI calls.
                if (! $dryRun) {
                    EditorialScheduleRun::query()
                        ->where('editorial_schedule_id', $schedule->id)
                        ->where('scheduled_for', $scheduledFor)
                        ->whereNull('completed_at')
                        ->update(['status' => 'failed', 'error_message' => Str::limit($e->getMessage(), 1000)]);
                    $this->advance($schedule, $scheduledFor->copy()->addMinute());
                }
            }
        }

        return $summary;
    }

    public function createRunForSchedule(EditorialSchedule $schedule, Carbon $scheduledFor, array $options = []): EditorialScheduleRun
    {
        $existing = EditorialScheduleRun::query()
            ->where('editorial_schedule_id', $schedule->id)
            ->where('scheduled_for', $scheduledFor)
            ->first();

        if ($existing) {
            return $existing;
        }

        if (($options['dry_run'] ?? false) === true) {
            return new EditorialScheduleRun([
                'editorial_schedule_id' => $schedule->id,
                'scheduled_for' => $scheduledFor,
                'status' => 'created',
            ]);
        }

        $run = EditorialScheduleRun::query()->create([
            'editorial_schedule_id' => $schedule->id,
            'scheduled_for' => $scheduledFor,
            'status' => 'created',
            'started_at' => now(),
        ]);

        if (($schedule->auto_create_prompt_run ?? true) && $schedule->bulletinType) {
            $promptRun = $this->promptRunService->createFromBulletinType($schedule->bulletinType, null, $scheduledFor->toIso8601String());

            $promptRun->forceFill([
                'editorial_schedule_id' => $schedule->id,
                'editorial_schedule_run_id' => $run->id,
            ])->save();

            $run->forceFill([
                'bulletin_prompt_run_id' => $promptRun->id,
                'status' => 'prompt_run_created',
            ])->save();

            if (($options['generate_prompts'] ?? false) || ($schedule->auto_generate_prompt ?? true)) {
                $this->promptRunService->generatePrompt($promptRun);
                $run->forceFill(['status' => 'prompt_generated'])->save();
            }

            if ($schedule->auto_generate_ai_response && $schedule->auto_run_pipeline) {
                $this->pipelineService->run($promptRun->refresh(), $options['user'] ?? null, [
                    'allow_ai_call' => true,
                    'generate_metadata' => (bool) $schedule->auto_generate_metadata,
                    'extract_sources' => (bool) $schedule->auto_extract_sources,
                ]);

                $run->refresh();
            }

            $this->startAdditionalLanguages($schedule, $run, $scheduledFor, $options);
        }

        $schedule->last_run_at = $scheduledFor;
        $this->advance($schedule, $scheduledFor->copy()->addMinute());

        return $run->refresh();
    }

    private function startAdditionalLanguages(EditorialSchedule $schedule, EditorialScheduleRun $run, Carbon $scheduledFor, array $options): void
    {
        foreach ($schedule->bulletinType->allLanguages()->where('id', '!=', $schedule->bulletinType->language_id) as $language) {
            try {
                $promptRun = $this->promptRunService->createFromBulletinType($schedule->bulletinType, null, $scheduledFor->toIso8601String(), $language);
                $promptRun->forceFill([
                    'editorial_schedule_id' => $schedule->id,
                    'editorial_schedule_run_id' => $run->id,
                ])->save();

                if (($options['generate_prompts'] ?? false) || ($schedule->auto_generate_prompt ?? true)) {
                    $this->promptRunService->generatePrompt($promptRun);
                }

                if ($schedule->auto_generate_ai_response && $schedule->auto_run_pipeline) {
                    RunBulletinLanguageJob::dispatch($promptRun->id, (bool) $schedule->auto_generate_metadata, (bool) $schedule->auto_extract_sources);
                }
            } catch (\Throwable $exception) {
                // The main language is already done, so carry on with the rest.
                report($exception);
            }
        }
    }

    private function advance(EditorialSchedule $schedule, Carbon $from): void
    {
        $schedule->next_run_at = $schedule->run_frequency === 'once'
            ? null
            : $this->calculateNextRunAt($schedule, $from);
        $schedule->save();
    }

    public function calculateNextRunAt(EditorialSchedule $schedule, ?Carbon $from = null): ?Carbon
    {
        $timezone = $schedule->timezone ?: config('app.timezone');
        $fromLocal = ($from ?? now())->copy()->timezone($timezone);
        $configuredTime = $schedule->run_time ?: $schedule->scheduled_time ?: '08:00';
        $runTime = strlen((string) $configuredTime) === 5 ? ($configuredTime.':00') : $configuredTime;

        return match ($schedule->run_frequency ?: 'daily') {
            'once' => $this->nextOnce($schedule, $fromLocal, $runTime)?->utc(),
            'weekly' => $this->nextWeekly($schedule, $fromLocal, $runTime)->utc(),
            'weekdays' => $this->nextByWeekdays($fromLocal, $runTime, [1,2,3,4,5])->utc(),
            'weekends' => $this->nextByWeekdays($fromLocal, $runTime, [0,6])->utc(),
            'selected_days' => $this->nextWeekly($schedule, $fromLocal, $runTime)->utc(),
            'monthly' => $this->nextMonthly($schedule, $fromLocal, $runTime)->utc(),
            'custom' => $this->nextWeekly($schedule, $fromLocal, $runTime)->utc(),
            default => $this->nextDaily($fromLocal, $runTime)->utc(),
        };
    }

    public function isDue(EditorialSchedule $schedule, ?Carbon $now = null): bool
    {
        $now ??= now();

        return (bool) (
            $schedule->is_active
            && $schedule->bulletinType?->is_active
            && $schedule->next_run_at !== null
            && Carbon::parse($schedule->next_run_at)->lessThanOrEqualTo($now)
        );
    }

    private function nextDaily(Carbon $fromLocal, string $runTime): Carbon
    {
        $candidate = $fromLocal->copy()->setTimeFromTimeString($runTime);

        return $candidate->greaterThan($fromLocal) ? $candidate : $candidate->addDay();
    }

    private function nextOnce(EditorialSchedule $schedule, Carbon $fromLocal, string $runTime): ?Carbon
    {
        if (! $schedule->scheduled_date) {
            return null;
        }

        $candidate = Carbon::parse($schedule->scheduled_date, $fromLocal->timezone)->setTimeFromTimeString($runTime);

        return $candidate->greaterThan($fromLocal) ? $candidate : null;
    }

    private function nextWeekly(EditorialSchedule $schedule, Carbon $fromLocal, string $runTime): Carbon
    {
        $dayMap = ['sunday' => 0, 'monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4, 'friday' => 5, 'saturday' => 6];
        $days = collect($schedule->run_days ?? [])->map(function ($value) use ($dayMap) {
            if (is_numeric($value)) {
                return ((int) $value) % 7;
            }
            return $dayMap[strtolower((string) $value)] ?? null;
        })->filter(fn ($day) => $day !== null)->values();

        if ($days->isEmpty()) {
            return $this->nextDaily($fromLocal, $runTime);
        }

        for ($i = 0; $i < 14; $i++) {
            $candidate = $fromLocal->copy()->addDays($i)->setTimeFromTimeString($runTime);
            if ($days->contains($candidate->dayOfWeek) && $candidate->greaterThan($fromLocal)) {
                return $candidate;
            }
        }

        return $fromLocal->copy()->addWeek();
    }

    private function nextByWeekdays(Carbon $fromLocal, string $runTime, array $days): Carbon
    {
        for ($i = 0; $i < 14; $i++) {
            $candidate = $fromLocal->copy()->addDays($i)->setTimeFromTimeString($runTime);
            if (in_array($candidate->dayOfWeek, $days, true) && $candidate->greaterThan($fromLocal)) {
                return $candidate;
            }
        }

        return $fromLocal->copy()->addDay();
    }

    private function nextMonthly(EditorialSchedule $schedule, Carbon $fromLocal, string $runTime): Carbon
    {
        $monthDay = (int) data_get($schedule->metadata, 'month_day', $schedule->next_run_at?->timezone($fromLocal->timezone)->day ?? 1);
        $monthDay = max(1, min(31, $monthDay));

        $candidate = $this->monthlyCandidate($fromLocal, $monthDay, $runTime);

        return $candidate->greaterThan($fromLocal)
            ? $candidate
            : $this->monthlyCandidate($fromLocal->copy()->addMonthNoOverflow()->startOfMonth(), $monthDay, $runTime);
    }

    private function monthlyCandidate(Carbon $month, int $monthDay, string $runTime): Carbon
    {
        return $month
            ->copy()
            ->day(min($monthDay, $month->daysInMonth))
            ->setTimeFromTimeString($runTime);
    }
}
