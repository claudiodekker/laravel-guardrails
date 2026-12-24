<?php

use ClaudioDekker\LaravelGuardrails\Checks\Php\Database\NoUnlockedWrites;
use ClaudioDekker\LaravelGuardrails\Kind;
use ClaudioDekker\LaravelGuardrails\Testing\TestFile;

it('passes a write on a model picked out of locked records', function (string $read) {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/SwapHolidays.php', <<<PHP
        <?php

        namespace App\Actions;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class SwapHolidays
        {
            public function handle(Holiday \$other, Holiday \$holiday, array \$attributes): void
            {
                DB::transaction(function () use (\$other, \$holiday, \$attributes) {
                    {$read}

                    \$target->update(\$attributes);
                });
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([]);
})->with([
    'firstWhere() on a locked collection' => '$locked = Holiday::query()->whereKey([$other->id, $holiday->id])->lockForUpdate()->get(); $target = $locked->firstWhere("id", $holiday->id);',
    'find() on a locked collection keyed on the way' => '$locked = Holiday::query()->lockForUpdate()->get()->keyBy("id"); $target = $locked->find($holiday->id);',
    'a pick through a second variable' => '$locked = Holiday::query()->lockForUpdate()->get(); $open = $locked->where("open", true); $target = $open->firstWhere("id", $holiday->id);',
    'a locked collection reassigned from itself' => '$locked = Holiday::query()->lockForUpdate()->get(); $locked = $locked->keyBy("id"); $target = $locked->find($holiday->id);',
    'find() on a locked query' => '$query = Holiday::query()->lockForUpdate(); $target = $query->find($holiday->id);',
]);

it('fails a write on a model picked out of records that may not be locked', function (string $read) {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/SwapHolidays.php', <<<PHP
        <?php

        namespace App\Actions;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class SwapHolidays
        {
            public function handle(Holiday \$holiday, array \$attributes, bool \$force): void
            {
                DB::transaction(function () use (\$holiday, \$attributes, \$force) {
                    {$read}

                    \$target->update(\$attributes);
                });
            }
        }
        PHP);

    expect($file->reports(new NoUnlockedWrites))->toBe([
        ['line' => 15, 'message' => 'Re-read [$target] with lockForUpdate(): firstWhere() takes no lock.'],
    ]);
})->with([
    'no lock' => '$holidays = Holiday::query()->get(); $target = $holidays->firstWhere("id", $holiday->id);',
    'a lock in one branch' => '$holidays = Holiday::query()->get(); if ($force) { $holidays = Holiday::query()->lockForUpdate()->get(); } $target = $holidays->firstWhere("id", $holiday->id);',
    'unlocked records mixed into locked ones' => '$locked = Holiday::query()->lockForUpdate()->get(); $target = $locked->merge(Holiday::query()->get())->firstWhere("id", $holiday->id);',
    'a variable that starts from itself' => '$holidays = $holidays->values(); $target = $holidays->firstWhere("id", $holiday->id);',
]);

it('fails a write outside a transaction on a model picked out of a locked collection', function () {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/SwapHolidays.php', <<<'PHP'
        <?php

        namespace App\Actions;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class SwapHolidays
        {
            public function handle(Holiday $holiday, array $attributes): void
            {
                $locked = Holiday::query()->lockForUpdate()->get();
                $target = $locked->firstWhere('id', $holiday->id);

                $target->update($attributes);
            }
        }
        PHP);

    expect($file->reports(new NoUnlockedWrites))->toBe([
        ['line' => 15, 'message' => 'Move the locked re-read and the write inside DB::transaction(): outside one, the lock is released as soon as the read returns.'],
    ]);
});

it('judges a pick from a locked query built in many optional steps within seconds', function () {
    $steps = str_repeat('if ($attributes) { $query = $query->where("open", true); } ', 14);

    $file = TestFile::of(Kind::SOURCE, 'app/Actions/SwapHolidays.php', <<<PHP
        <?php

        namespace App\Actions;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class SwapHolidays
        {
            public function handle(Holiday \$holiday, array \$attributes): void
            {
                DB::transaction(function () use (\$holiday, \$attributes) {
                    \$query = Holiday::query()->lockForUpdate();
                    {$steps}

                    \$query->find(\$holiday->id)->update(\$attributes);
                });
            }
        }
        PHP);

    $startedAt = microtime(true);

    expect($file->lines(new NoUnlockedWrites))->toBe([])
        ->and(microtime(true) - $startedAt)->toBeLessThan(5);
});
