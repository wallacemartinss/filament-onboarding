<?php

declare(strict_types = 1);

namespace Wallacemartinss\FilamentOnboarding\Tests\Feature;

use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\{Request, Response};
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\{DB, Event};
use Illuminate\Support\Str;
use Wallacemartinss\FilamentOnboarding\Enums\{CompletionMode, StepType};
use Wallacemartinss\FilamentOnboarding\Facades\Onboarding;
use Wallacemartinss\FilamentOnboarding\Models\{OnboardingFlow, OnboardingStep};
use Wallacemartinss\FilamentOnboarding\Tests\Fixtures\Subject;
use Wallacemartinss\FilamentOnboarding\Tests\TestCase;

/**
 * A panel page asks for onboarding from several places at once: the launcher in
 * the layout, the progress page deciding whether it has a seat in the menu (which
 * Filament asks more than once), the checklist widget, the visit the launcher
 * records. Each of them calls Onboarding::current().
 *
 * The progress and the condition checks are memoised on the SubjectOnboarding,
 * so each of those calls used to start from nothing: a real panel read both
 * progress tables ten times on one dashboard, and ran every condition step's
 * check as many times again. One subject, in one scope, is one object for the
 * length of the request.
 */
class OneOnboardingPerRequestTest extends TestCase
{
    private Subject $subject;

    private Subject $tenant;

    private int $conditionChecks = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->subject = Subject::create(['name' => 'Ada']);
        $this->tenant  = Subject::create(['name' => 'Acme']);

        Onboarding::resolveSubjectUsing(fn (): Subject => $this->subject);
        Onboarding::resolveScopeUsing(fn (): Subject => $this->tenant);

        Onboarding::condition('never-yet', function (): bool {
            $this->conditionChecks++;

            return false;
        });

        $flow = OnboardingFlow::create([
            'key'       => 'journey',
            'title'     => ['en' => 'Get started'],
            'is_active' => true,
        ]);

        OnboardingStep::create([
            'flow_id'         => $flow->id,
            'key'             => 'tick-me',
            'type'            => StepType::Task,
            'title'           => ['en' => 'Tick me'],
            'completion_mode' => CompletionMode::Manual,
            'is_required'     => false,
        ]);

        OnboardingStep::create([
            'flow_id'         => $flow->id,
            'key'             => 'by-condition',
            'type'            => StepType::Task,
            'title'           => ['en' => 'Done on its own'],
            'completion_mode' => CompletionMode::Condition,
            'condition_key'   => 'never-yet',
            'is_required'     => false,
        ]);

        // The definitions are cached; what is measured here is the progress.
        Onboarding::flows();
    }

    public function test_the_progress_is_read_once_however_many_surfaces_ask(): void
    {
        $reads = $this->countProgressReads(function (): void {
            foreach (range(1, 5) as $surface) {
                Onboarding::current()?->flows();
            }
        });

        $this->assertSame(
            ['onboarding_flow_progress' => 1, 'onboarding_step_progress' => 1],
            $reads,
        );
    }

    public function test_a_condition_is_checked_once_however_many_surfaces_ask(): void
    {
        foreach (range(1, 5) as $surface) {
            Onboarding::current()?->flows();
        }

        $this->assertSame(1, $this->conditionChecks);
    }

    public function test_the_explicit_api_and_the_panel_share_the_same_progress(): void
    {
        Onboarding::current()?->flows();

        Onboarding::for($this->subject, $this->tenant)->complete('tick-me');

        $this->assertTrue(Onboarding::current()?->flow('journey')?->step('tick-me')?->isCompleted() ?? false);
    }

    public function test_another_scope_is_another_onboarding(): void
    {
        $other = Subject::create(['name' => 'Globex']);

        Onboarding::for($this->subject, $this->tenant)->complete('tick-me');

        $this->assertFalse(Onboarding::for($this->subject, $other)->flow('journey')?->step('tick-me')?->isCompleted() ?? false);
    }

    public function test_the_next_unit_of_work_reads_the_progress_again(): void
    {
        Onboarding::current()?->flows();

        // Some other process ticks the step.
        DB::table('onboarding_step_progress')->insert([
            'id'           => (string) Str::uuid(),
            'subject_type' => $this->subject->getMorphClass(),
            'subject_id'   => $this->subject->getKey(),
            'scope_type'   => $this->tenant->getMorphClass(),
            'scope_id'     => $this->tenant->getKey(),
            'flow_id'      => OnboardingFlow::query()->value('id'),
            'step_id'      => OnboardingStep::query()->where('key', 'tick-me')->value('id'),
            'completed_at' => now(),
            'created_at'   => now(),
            'updated_at'   => now(),
        ]);

        Event::dispatch(new JobProcessing('redis', $this->createMock(Job::class)));

        $this->assertTrue(Onboarding::current()?->flow('journey')?->step('tick-me')?->isCompleted() ?? false);
    }

    public function test_the_next_request_is_a_new_onboarding(): void
    {
        $first = Onboarding::current();

        Event::dispatch(new RequestHandled(Request::create('/'), new Response()));

        $this->assertNotSame($first, Onboarding::current());
    }

    public function test_one_request_hands_out_one_onboarding(): void
    {
        $this->assertSame(Onboarding::current(), Onboarding::current());
        $this->assertSame(Onboarding::current(), Onboarding::for($this->subject, $this->tenant));
    }

    /**
     * @return array<string, int>
     */
    private function countProgressReads(callable $callback): array
    {
        $reads = ['onboarding_flow_progress' => 0, 'onboarding_step_progress' => 0];

        DB::listen(function (QueryExecuted $query) use (&$reads): void {
            foreach (array_keys($reads) as $table) {
                if (str_starts_with($query->sql, "select * from \"{$table}\"")) {
                    $reads[$table]++;
                }
            }
        });

        $callback();

        return $reads;
    }
}
