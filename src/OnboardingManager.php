<?php

declare(strict_types = 1);

namespace Wallacemartinss\FilamentOnboarding;

use Closure;
use Illuminate\Database\Eloquent\{Collection, Model};
use Illuminate\Support\Facades\Cache;
use Wallacemartinss\FilamentOnboarding\Conditions\{ConditionRegistry, RecordedCondition};
use Wallacemartinss\FilamentOnboarding\Models\{OnboardingCondition, OnboardingFlow, OnboardingFlowProgress, OnboardingPreference, OnboardingStep, OnboardingStepProgress};

class OnboardingManager
{
    protected ?Closure $subjectResolver = null;

    protected ?Closure $scopeResolver = null;

    protected ?Closure $urlParametersResolver = null;

    protected ?Closure $skipResolver = null;

    /** @var Collection<int, OnboardingFlow>|null */
    protected ?Collection $memoizedFlows = null;

    /**
     * One SubjectOnboarding per subject and scope, for the length of a request.
     * Its progress and its condition checks are memoised on the object, so a
     * fresh one per call would read both progress tables, and run every
     * condition step's check, once for each surface that asks.
     *
     * @var array<string, SubjectOnboarding>
     */
    protected array $memoizedSubjects = [];

    public function __construct(protected ConditionRegistry $conditions)
    {
    }

    /**
     * Register a named check a step can be completed by.
     *
     * @param  Closure|class-string  $condition
     */
    public function condition(string $key, Closure|string $condition, ?string $label = null): static
    {
        $this->conditions->register($key, $condition, $label);

        return $this;
    }

    public function conditions(): ConditionRegistry
    {
        return $this->conditions;
    }

    /**
     * Onboarding as seen by one subject — the authenticated user, unless told
     * otherwise — within an optional scope, such as the current tenant.
     */
    public function for(?Model $subject = null, ?Model $scope = null): SubjectOnboarding
    {
        $subject ??= $this->resolveSubject();

        if (!$subject instanceof Model) {
            throw new \RuntimeException('Onboarding needs a subject: pass one to Onboarding::for(), or teach it how to find one with Onboarding::resolveSubjectUsing().');
        }

        return $this->memoizedSubject($subject, $scope ?? $this->resolveScope());
    }

    /**
     * Onboarding for whoever is browsing right now — null when nobody is, and
     * null when the per-subject switch says this person is done with it.
     */
    public function current(): ?SubjectOnboarding
    {
        $subject = $this->resolveSubject();

        if (!$subject instanceof Model) {
            return null;
        }

        $scope = $this->resolveScope();

        if ($this->shouldSkip($subject, $scope)) {
            return null;
        }

        return $this->memoizedSubject($subject, $scope);
    }

    /**
     * The same object for the same subject in the same scope, so that the
     * launcher, the menu, the widget and the explicit API all read — and write —
     * one copy of the progress.
     */
    protected function memoizedSubject(Model $subject, ?Model $scope): SubjectOnboarding
    {
        $key = $this->memoKey($subject) . '|' . ($scope instanceof Model ? $this->memoKey($scope) : '-');

        return $this->memoizedSubjects[$key] ??= new SubjectOnboarding($this, $subject, $scope);
    }

    /**
     * A model not yet saved has no key to tell it apart: it gets an object of
     * its own rather than sharing one with every other unsaved model.
     */
    protected function memoKey(Model $model): string
    {
        $id = $model->getKey();

        return $model->getMorphClass() . ':' . (is_scalar($id) ? (string) $id : '#' . spl_object_id($model));
    }

    /**
     * The per-subject switch: answer true and onboarding stays out of that
     * person's way entirely — no surfaces mount, and none of the progress
     * tables are read. The closure is the only thing that runs on their
     * requests, so keep it to something already in memory: a column on the
     * user, typically.
     *
     * This gates what the *panel* shows. Onboarding::for() ignores it on
     * purpose — it is the explicit API, and "reset this person's onboarding"
     * must reach exactly the people the switch has hidden.
     */
    public function skipWhen(?Closure $callback): static
    {
        $this->skipResolver = $callback;

        return $this;
    }

    public function shouldSkip(Model $subject, ?Model $scope = null): bool
    {
        return $this->skipResolver !== null && (bool) ($this->skipResolver)($subject, $scope);
    }

    public function resolveSubjectUsing(?Closure $callback): static
    {
        $this->subjectResolver = $callback;

        return $this;
    }

    public function resolveScopeUsing(?Closure $callback): static
    {
        $this->scopeResolver = $callback;

        return $this;
    }

    /**
     * Parameters filling {placeholders} in step URLs — `{tenant}`, typically.
     */
    public function resolveUrlParametersUsing(?Closure $callback): static
    {
        $this->urlParametersResolver = $callback;

        return $this;
    }

    public function resolveSubject(): ?Model
    {
        $subject = $this->subjectResolver ? ($this->subjectResolver)() : null;

        return $subject instanceof Model ? $subject : null;
    }

    public function resolveScope(): ?Model
    {
        $scope = $this->scopeResolver ? ($this->scopeResolver)() : null;

        return $scope instanceof Model ? $scope : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function urlParameters(): array
    {
        $parameters = $this->urlParametersResolver ? ($this->urlParametersResolver)() : [];

        return is_array($parameters) ? $parameters : [];
    }

    /**
     * Every active flow with its active steps. Definitions change rarely and are
     * read on every panel request, so they are cached until one is written.
     *
     * @return Collection<int, OnboardingFlow>
     */
    public function flows(?string $panelId = null): Collection
    {
        $flows = $this->cachedFlows();

        if ($panelId !== null) {
            $flows = $flows->filter(
                fn (OnboardingFlow $flow): bool => $flow->panel_id === null || $flow->panel_id === $panelId
            );
        }

        return $flows->values();
    }

    public function flow(string $key, ?string $panelId = null): ?OnboardingFlow
    {
        return $this->flows($panelId)->firstWhere('key', $key);
    }

    /**
     * The conditions an author built in the panel, ready for the registry.
     *
     * Cached alongside the flows, and for the same reason: this is read on every
     * page (a visibility check asks the registry, and the registry asks here), and
     * it changes only when somebody writes one.
     *
     * @return array<string, array{condition: \Closure, label: string}>
     */
    public function recordedConditions(): array
    {
        $conditions = [];

        foreach ($this->cachedConditions() as $record) {
            $conditions[$record->key] = [
                'condition' => fn (Model $subject, ?Model $scope = null): bool => (new RecordedCondition($record))->passes($subject, $scope),
                'label'     => $record->translate('label') ?? $record->key,
            ];
        }

        return $conditions;
    }

    public function flushCache(): void
    {
        $this->forgetMemoized();

        $this->cacheStore()->forget($this->cacheKey());
        $this->cacheStore()->forget($this->cacheKey('conditions'));
    }

    /**
     * Drop what *this process* is holding in memory, and nothing else.
     *
     * Not the same thing as flushCache(). That one throws away what every
     * process shares, which is right the moment somebody writes a definition
     * and wrong on the way into an ordinary request — it would put the whole
     * panel back on the database, once per request, for ever.
     *
     * This drops only the copy this object happens to be carrying, so the next
     * question goes back to the shared cache and reads what is actually in it.
     *
     * Under PHP-FPM it never needs calling: the process ends, and the memo with
     * it. Under a worker that survives the request — Octane, or `queue:work` —
     * the manager is the same object on the next one, and "once per request"
     * quietly becomes "once per worker". The write that would have cleared it
     * happened in a *different* process, where the model events fired; this one
     * never heard about it, and would go on serving definitions that no longer
     * exist until somebody restarted it.
     */
    public function forgetMemoized(): void
    {
        $this->memoizedFlows = null;

        // Progress read on the last request, or the last job, was somebody
        // else's moment: the next one reads it again.
        $this->memoizedSubjects = [];

        // The registry read the panel's conditions into memory when the first
        // question of this request was asked. That copy is now yesterday's.
        $this->conditions->forgetRecords();
    }

    /** @return class-string<OnboardingFlow> */
    public function flowModel(): string
    {
        return config('filament-onboarding.models.flow', OnboardingFlow::class);
    }

    /** @return class-string<OnboardingStep> */
    public function stepModel(): string
    {
        return config('filament-onboarding.models.step', OnboardingStep::class);
    }

    /** @return class-string<OnboardingFlowProgress> */
    public function flowProgressModel(): string
    {
        return config('filament-onboarding.models.flow_progress', OnboardingFlowProgress::class);
    }

    /** @return class-string<OnboardingStepProgress> */
    public function stepProgressModel(): string
    {
        return config('filament-onboarding.models.step_progress', OnboardingStepProgress::class);
    }

    /** @return class-string<OnboardingPreference> */
    public function preferenceModel(): string
    {
        return config('filament-onboarding.models.preferences', OnboardingPreference::class);
    }

    /** @return class-string<OnboardingCondition> */
    public function conditionModel(): string
    {
        return config('filament-onboarding.models.condition', OnboardingCondition::class);
    }

    /**
     * @return array<int, string>
     */
    public function locales(): array
    {
        $locales = config('filament-onboarding.locales', []);

        return filled($locales) ? array_values((array) $locales) : [app()->getLocale()];
    }

    /**
     * The conditions written in the panel — the same array-only cache the flows
     * get, for the same reason, and rebuilt into models on the way out.
     *
     * @return Collection<int, OnboardingCondition>
     */
    protected function cachedConditions(): Collection
    {
        if (!config('filament-onboarding.cache.enabled', true)) {
            return $this->queryConditions();
        }

        $cached = $this->cacheStore()->get($this->cacheKey('conditions'));

        /** @var class-string<OnboardingCondition> $model */
        $model = $this->conditionModel();

        if (is_array($cached)) {
            $records = [];

            foreach ($cached as $attributes) {
                if (!is_array($attributes)) {
                    $records = null;

                    break;
                }

                $records[] = (new $model())->newFromBuilder($attributes);
            }

            if ($records !== null) {
                return new Collection($records);
            }
        }

        $conditions = $this->queryConditions();

        $this->cacheStore()->put(
            $this->cacheKey('conditions'),
            $conditions->map(fn (OnboardingCondition $condition): array => $condition->getAttributes())->values()->all(),
            (int) config('filament-onboarding.cache.ttl', 3600),
        );

        return $conditions;
    }

    /**
     * @return Collection<int, OnboardingCondition>
     */
    protected function queryConditions(): Collection
    {
        /** @var class-string<OnboardingCondition> $model */
        $model = $this->conditionModel();

        return $model::query()->active()->orderBy('key')->get();
    }

    /**
     * The definitions, from cache when there is one.
     *
     * What goes into the cache is **arrays, never objects**. Laravel refuses to
     * unserialize classes out of the cache unless the application lists them —
     * `cache.serializable_classes` is `false` in a stock Laravel 13, to keep a
     * leaked APP_KEY from turning cached objects into a gadget chain. Handing it
     * a Collection of Eloquent models therefore writes fine and reads back as
     * `__PHP_Incomplete_Class`: the second request of the panel's life, and every
     * one after it, dies on the return type — on every page, since the launcher
     * lives in the layout.
     *
     * So the models are taken apart on the way in and rebuilt on the way out. A
     * cache holding anything else (an object written by an older release, junk
     * from a shared prefix) reads as a miss, is re-queried and overwritten.
     *
     * @return Collection<int, OnboardingFlow>
     */
    protected function cachedFlows(): Collection
    {
        return $this->memoizedFlows ??= $this->readFlows();
    }

    /**
     * @return Collection<int, OnboardingFlow>
     */
    protected function readFlows(): Collection
    {
        if (!config('filament-onboarding.cache.enabled', true)) {
            return $this->queryFlows();
        }

        $cached = $this->cacheStore()->get($this->cacheKey());

        $flows = is_array($cached) ? $this->hydrateFlows($cached) : null;

        if ($flows instanceof Collection) {
            return $flows;
        }

        $flows = $this->queryFlows();

        $this->cacheStore()->put(
            $this->cacheKey(),
            $this->dehydrateFlows($flows),
            (int) config('filament-onboarding.cache.ttl', 3600),
        );

        return $flows;
    }

    /**
     * Flows and their steps as the database handed them over: plain attributes,
     * no objects anywhere.
     *
     * @param  Collection<int, OnboardingFlow>  $flows
     * @return array<int, array{flow: array<string, mixed>, steps: array<int, array<string, mixed>>}>
     */
    protected function dehydrateFlows(Collection $flows): array
    {
        return $flows
            ->map(fn (OnboardingFlow $flow): array => [
                'flow'  => $flow->getAttributes(),
                'steps' => $flow->steps
                    ->map(fn (OnboardingStep $step): array => $step->getAttributes())
                    ->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * Rebuild what dehydrateFlows() took apart. Anything that is not the shape
     * it wrote is treated as a miss rather than trusted.
     *
     * @param  array<mixed>  $cached
     * @return Collection<int, OnboardingFlow>|null
     */
    protected function hydrateFlows(array $cached): ?Collection
    {
        /** @var class-string<OnboardingFlow> $flowModel */
        $flowModel = $this->flowModel();

        /** @var class-string<OnboardingStep> $stepModel */
        $stepModel = $this->stepModel();

        $flows = [];

        foreach ($cached as $row) {
            if (!is_array($row) || !is_array($row['flow'] ?? null) || !is_array($row['steps'] ?? null)) {
                return null;
            }

            $steps = [];

            foreach ($row['steps'] as $attributes) {
                if (!is_array($attributes)) {
                    return null;
                }

                // newFromBuilder(), not make(): these attributes came out of the
                // database, so they are raw — the casts apply on the way out, and
                // the model knows it already exists.
                $steps[] = (new $stepModel())->newFromBuilder($attributes);
            }

            $flow = (new $flowModel())->newFromBuilder($row['flow']);

            $flow->setRelation('steps', new Collection($steps));

            $flows[] = $flow;
        }

        return new Collection($flows);
    }

    /**
     * @return Collection<int, OnboardingFlow>
     */
    protected function queryFlows(): Collection
    {
        /** @var class-string<OnboardingFlow> $model */
        $model = $this->flowModel();

        return $model::query()
            ->active()
            ->with(['steps' => fn ($query) => $query->where('is_active', true)->orderBy('sort_order')])
            ->orderBy('sort_order')
            ->get();
    }

    protected function cacheStore(): \Illuminate\Contracts\Cache\Repository
    {
        return Cache::store(config('filament-onboarding.cache.store'));
    }

    protected function cacheKey(string $for = 'flows'): string
    {
        return config('filament-onboarding.cache.prefix', 'filament-onboarding') . '.' . $for;
    }
}
