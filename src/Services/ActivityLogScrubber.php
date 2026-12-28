<?php

namespace Bernskiold\LaravelDataScrubber\Services;

use Bernskiold\LaravelDataScrubber\Contracts\Scrubbable;
use Bernskiold\LaravelDataScrubber\Contracts\ScrubsActivityLog;
use Bernskiold\LaravelDataScrubber\Contracts\ScrubStrategy;
use Bernskiold\LaravelDataScrubber\Data\ScrubbableFields;
use Bernskiold\LaravelDataScrubber\Exceptions\StrategyException;
use Bernskiold\LaravelDataScrubber\ScrubbingStrategies;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class ActivityLogScrubber
{
    /**
     * The LogsActivity trait in each supported version of the activity log (v4, v5).
     */
    protected const LOGS_ACTIVITY_TRAITS = [
        'Spatie\Activitylog\Traits\LogsActivity',
        'Spatie\Activitylog\Models\Concerns\LogsActivity',
    ];

    /**
     * The columns that can hold tracked changes: v4 keeps them in properties,
     * v5 in attribute_changes.
     */
    protected const CHANGE_COLUMNS = ['properties', 'attribute_changes'];

    /**
     * The Activity model class to use.
     *
     * @var class-string
     */
    protected string $activityModel;

    /**
     * The keys to scrub within the JSON columns that hold tracked changes.
     *
     * @var array<string>
     */
    protected array $propertyKeys;

    public function __construct()
    {
        $this->activityModel = config('activitylog.activity_model', 'Spatie\Activitylog\Models\Activity');
        $this->propertyKeys = config('data-scrubber.activity_log.property_keys', ['old', 'attributes']);
    }

    /**
     * Check if the model uses the LogsActivity trait of a supported activity log version.
     */
    public static function logsActivity(object $model): bool
    {
        return array_intersect(self::LOGS_ACTIVITY_TRAITS, class_uses_recursive($model)) !== [];
    }

    /**
     * Scrub activity log records for the given model.
     *
     * @param  Model&Scrubbable  $model
     * @return int Number of activity records scrubbed
     *
     * @throws StrategyException
     */
    public function scrub(Model $model): int
    {
        if (! class_exists($this->activityModel)) {
            return 0;
        }

        $scrubbableFields = $this->getScrubbableFields($model);
        if ($scrubbableFields->isEmpty()) {
            return 0;
        }

        $activities = $this->getActivityRecords($model);
        $count = 0;

        foreach ($activities as $activity) {
            if ($this->scrubActivity($activity, $scrubbableFields, $model)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Get the scrubbable fields configuration for the model.
     *
     * @param  Model&Scrubbable  $model
     */
    protected function getScrubbableFields(Model $model): ScrubbableFields
    {
        // Check if model has custom activity log fields
        if ($model instanceof ScrubsActivityLog) {
            $customFields = $model->activityLogScrubbableFields();
            if ($customFields !== null) {
                return $customFields;
            }
        }

        // Fall back to the model's standard scrubbable fields
        return $model->scrubbableFields();
    }

    /**
     * Get activity records for the given model.
     */
    protected function getActivityRecords(Model $model): Collection
    {
        $activityClass = $this->activityModel;

        // v5 can hold new records in memory until the request or job ends.
        if (class_exists('Spatie\Activitylog\Support\ActivityBuffer')) {
            app('Spatie\Activitylog\Support\ActivityBuffer')->flush();
        }

        return $activityClass::query()
            // Records from before a morph map was added hold the class name.
            ->whereIn('subject_type', array_unique([$model->getMorphClass(), $model::class]))
            ->where('subject_id', $model->getKey())
            ->get();
    }

    /**
     * Scrub a single activity record.
     *
     * @param  Model  $activity  The activity record to scrub
     * @param  Model&Scrubbable  $model  The original model being scrubbed
     * @return bool Whether the activity was modified
     *
     * @throws StrategyException
     */
    protected function scrubActivity(Model $activity, ScrubbableFields $scrubbableFields, Model $model): bool
    {
        foreach (self::CHANGE_COLUMNS as $column) {
            $values = $activity->getAttribute($column);

            if ($values === null) {
                continue;
            }

            $values = $values instanceof Collection ? $values->toArray() : (array) $values;
            $scrubbed = $values;

            foreach ($this->propertyKeys as $key) {
                if (is_array($values[$key] ?? null)) {
                    $scrubbed[$key] = $this->scrubPropertyData($values[$key], $scrubbableFields, $model);
                }
            }

            if ($scrubbed !== $values) {
                $activity->setAttribute($column, $scrubbed);
            }
        }

        return $activity->isDirty() && $activity->save();
    }

    /**
     * Scrub field values within a property data array.
     *
     * @param  array<string, mixed>  $data
     * @param  Model&Scrubbable  $model
     * @return array<string, mixed>
     *
     * @throws StrategyException
     */
    protected function scrubPropertyData(array $data, ScrubbableFields $scrubbableFields, Model $model): array
    {
        foreach ($scrubbableFields as $field => $strategyConfig) {
            if (! array_key_exists($field, $data)) {
                continue;
            }

            $strategy = $this->resolveStrategyInstance($strategyConfig);
            $data[$field] = $strategy->apply($data[$field], $model, $field);
        }

        return $data;
    }

    /**
     * Resolve a strategy instance from the configuration.
     *
     * @param  ScrubStrategy|class-string<ScrubStrategy>  $config
     *
     * @throws StrategyException
     */
    protected function resolveStrategyInstance(mixed $config): ScrubStrategy
    {
        return ScrubbingStrategies::resolve($config);
    }
}
