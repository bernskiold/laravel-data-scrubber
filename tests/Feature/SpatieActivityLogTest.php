<?php

use Bernskiold\LaravelDataScrubber\Events\Scrubbed;
use Bernskiold\LaravelDataScrubber\Listeners\LogScrubbedActivity;
use Bernskiold\LaravelDataScrubber\Listeners\ScrubActivityLogListener;
use Bernskiold\LaravelDataScrubber\Tests\Fixtures\TestModel;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Spatie\Activitylog\ActivitylogServiceProvider;
use Spatie\Activitylog\LogOptions as LogOptionsV4;
use Spatie\Activitylog\Models\Concerns\LogsActivity as LogsActivityV5;
use Spatie\Activitylog\Support\ActivityBuffer;
use Spatie\Activitylog\Support\LogOptions as LogOptionsV5;
use Spatie\Activitylog\Traits\LogsActivity as LogsActivityV4;

// The classes moved between v4 and v5 of the activity log. The tests run on both.
class_alias(class_exists(LogOptionsV5::class) ? LogOptionsV5::class : LogOptionsV4::class, 'LogOptionsAlias');

if (trait_exists(LogsActivityV5::class)) {
    trait LogsTestActivity
    {
        use LogsActivityV5;
    }
} else {
    trait LogsTestActivity
    {
        use LogsActivityV4;
    }
}

class LoggedTestModel extends TestModel
{
    use LogsTestActivity;

    public function getActivitylogOptions(): LogOptionsAlias
    {
        return LogOptionsAlias::defaults()->logOnly(['email', 'first_name', 'phone'])->logOnlyDirty();
    }
}

beforeEach(function () {
    app()->register(ActivitylogServiceProvider::class);

    // The log looks up the signed-in user. Laravel 12's session guard triggers
    // a deprecation on PHP 8.6, so use a guard without a session.
    config(['auth.guards.web.driver' => 'token']);

    // Holds the columns of both v4 (batch_uuid) and v5 (attribute_changes).
    Schema::create('activity_log', function (Blueprint $table) {
        $table->id();
        $table->string('log_name')->nullable();
        $table->text('description');
        $table->nullableMorphs('subject', 'subject');
        $table->string('event')->nullable();
        $table->nullableMorphs('causer', 'causer');
        $table->json('attribute_changes')->nullable();
        $table->json('properties')->nullable();
        $table->uuid('batch_uuid')->nullable();
        $table->timestamps();
    });

    Event::listen(Scrubbed::class, ScrubActivityLogListener::class);
});

afterEach(fn () => Relation::morphMap([], false));

function loggedModel(): LoggedTestModel
{
    $model = LoggedTestModel::create(['email' => 'jane@example.com', 'first_name' => 'Jane', 'phone' => '555-1234']);
    $model->update(['email' => 'jane.doe@example.com']);

    return $model;
}

it('removes the old values from every log record, including the one the scrub creates', function () {
    $model = loggedModel();
    $other = loggedModel();

    $model->scrub();

    $records = DB::table('activity_log')->where('subject_id', $model->id)->get();

    expect($records)->toHaveCount(3)
        ->and($records->toJson())
        ->toContain("deleted-{$model->id}@anonymized.local")
        ->not->toContain('jane')
        ->not->toContain('Jane')
        ->not->toContain('555-1234');

    expect(DB::table('activity_log')->where('subject_id', $other->id)->get()->toJson())->toContain('jane.doe@example.com');
});

it('finds log records from before the model had a morph alias', function () {
    $model = loggedModel();
    Relation::morphMap(['logged' => LoggedTestModel::class]);

    $model->scrub();

    expect(DB::table('activity_log')->distinct()->pluck('subject_type')->all())->toEqualCanonicalizing([LoggedTestModel::class, 'logged'])
        ->and(DB::table('activity_log')->get()->toJson())->not->toContain('example.com');
});

it('scrubs log records that are still in the buffer', function () {
    config(['activitylog.buffer.enabled' => true]);
    $model = loggedModel();

    $model->scrub();
    app(ActivityBuffer::class)->flush();

    expect(DB::table('activity_log')->count())->toBe(3)
        ->and(DB::table('activity_log')->get()->toJson())->not->toContain('example.com');
})->skip(fn () => ! class_exists(ActivityBuffer::class), 'Only v5 buffers log records.');

it('logs that a record was scrubbed without the values', function () {
    Event::listen(Scrubbed::class, LogScrubbedActivity::class);
    $model = loggedModel();

    $model->scrub();

    $record = DB::table('activity_log')->where('event', 'data_scrubbed')->sole();

    expect(json_decode($record->properties, true)['scrubbed_fields']['email'])->toBe('AnonymizeEmailWithIdStrategy');
});
