<?php

use ClaudioDekker\LaravelGuardrails\Checks\Php\Database\NoUnlockedWrites;
use ClaudioDekker\LaravelGuardrails\Kind;
use ClaudioDekker\LaravelGuardrails\Testing\TestFile;

it('fails a write on a copy that one of its possible values leaves unlocked', function (string $read) {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/UpdateHoliday.php', <<<PHP
        <?php

        namespace App\Actions;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class UpdateHoliday
        {
            public function handle(Holiday \$holiday, array \$attributes, bool \$force): void
            {
                DB::transaction(function () use (\$holiday, \$attributes, \$force) {
                    \$copy = {$read};
                    \$copy->update(\$attributes);
                });
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([14]);
})->with([
    'a ternary' => '$force ? Holiday::query()->whereKey($holiday->id)->lockForUpdate()->firstOrFail() : Holiday::find($holiday->id)',
    'a short ternary' => 'Holiday::query()->whereKey($holiday->id)->lockForUpdate()->first() ?: $holiday',
    'a fallback with ??' => 'Holiday::query()->whereKey($holiday->id)->lockForUpdate()->first() ?? $holiday',
    'a match' => 'match ($force) { true => Holiday::lockForUpdate()->findOrFail($holiday->id), false => $holiday->fresh() }',
]);

it('passes a write on a copy that every one of its possible values re-reads under a lock', function (string $read) {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/UpdateHoliday.php', <<<PHP
        <?php

        namespace App\Actions;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class UpdateHoliday
        {
            public function handle(Holiday \$holiday, array \$attributes, bool \$force): void
            {
                DB::transaction(function () use (\$holiday, \$attributes, \$force) {
                    \$copy = {$read};
                    \$copy->update(\$attributes);
                });
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([]);
})->with([
    'a ternary' => '$force ? Holiday::lockForUpdate()->findOrFail($holiday->id) : new Holiday',
    'a fallback with ??' => 'Holiday::query()->whereKey($holiday->id)->lockForUpdate()->first() ?? new Holiday',
]);

it('fails a write on a copy returned from a transaction that has ended', function (string $read) {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/UpdateHoliday.php', <<<PHP
        <?php

        namespace App\Actions;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class UpdateHoliday
        {
            public function handle(Holiday \$holiday, array \$attributes): void
            {
                \$copy = {$read};

                DB::transaction(fn () => \$copy->update(\$attributes));
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([14]);
})->with([
    'a re-read without a lock' => 'DB::transaction(fn () => Holiday::find($holiday->id))',
    'a re-read under a lock' => 'DB::transaction(function () use ($holiday) { return Holiday::query()->whereKey($holiday->id)->lockForUpdate()->firstOrFail(); })',
]);

it('fails a write on the model that is re-read under a lock on only some paths to it', function (string $read) {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/UpdateHoliday.php', <<<PHP
        <?php

        namespace App\Actions;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class UpdateHoliday
        {
            public function handle(Holiday \$holiday, array \$attributes, bool \$force): void
            {
                DB::transaction(function () use (\$holiday, \$attributes, \$force) {
                    {$read}
                    \$holiday->update(\$attributes);
                });
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([14]);
})->with([
    'in one branch of an if' => 'if ($force) { $holiday = Holiday::lockForUpdate()->findOrFail($holiday->id); }',
    'in one branch, after a re-read without a lock' => '$holiday = Holiday::find($holiday->id); if ($force) { $holiday = Holiday::lockForUpdate()->findOrFail($holiday->id); }',
    'in a loop' => 'foreach ([1, 2] as $day) { $holiday = Holiday::lockForUpdate()->findOrFail($holiday->id); }',
    'on one side of &&' => '$force && $holiday = Holiday::lockForUpdate()->findOrFail($holiday->id);',
    'in a closure' => '$lock = function () use (&$holiday) { $holiday = Holiday::lockForUpdate()->findOrFail($holiday->id); };',
]);

it('passes a write on the model that is re-read under a lock on every path to it', function (string $read) {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/UpdateHoliday.php', <<<PHP
        <?php

        namespace App\Actions;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class UpdateHoliday
        {
            public function handle(Holiday \$holiday, array \$attributes): void
            {
                DB::transaction(function () use (\$holiday, \$attributes) {
                    {$read}
                    \$holiday->update(\$attributes);
                });
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([]);
})->with([
    'after a re-read without a lock' => '$holiday = Holiday::find($holiday->id); $holiday = Holiday::lockForUpdate()->findOrFail($holiday->id);',
    'in the condition of an if' => 'if (! $holiday = Holiday::lockForUpdate()->find($holiday->id)) { return; }',
]);

it('fails a write in a loop on a copy that the loop may give a value read without a lock', function (string $loop) {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/UpdateHoliday.php', <<<PHP
        <?php

        namespace App\Actions;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class UpdateHoliday
        {
            public function handle(Holiday \$holiday, array \$attributes, bool \$force): void
            {
                DB::transaction(function () use (\$holiday, \$attributes, \$force) {
                    \$copy = Holiday::lockForUpdate()->findOrFail(\$holiday->id);
                    {$loop}
                });
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([14]);
})->with([
    'a re-read without a lock after it in a foreach' => 'foreach ([1, 2] as $day) { $copy->update($attributes); $copy = Holiday::find($holiday->id); }',
    'the handed model after it in a while' => 'while ($force) { $copy->update($attributes); $copy = $holiday; }',
    'the handed model after it in a do-while' => 'do { $copy->update($attributes); $copy = $holiday; } while ($force);',
    'the handed model after it in a for' => 'for ($day = 0; $day < 2; $day++) { $copy->update($attributes); $copy = $holiday; }',
    'the handed model before a loop that re-reads under a lock after it' => '$copy = $holiday; while ($force) { $copy->update($attributes); $copy = Holiday::lockForUpdate()->findOrFail($holiday->id); }',
]);

it('passes a write in a loop on a copy that the loop re-reads under a lock', function (string $loop) {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/UpdateHoliday.php', <<<PHP
        <?php

        namespace App\Actions;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class UpdateHoliday
        {
            public function handle(Holiday \$holiday, array \$attributes, bool \$force): void
            {
                DB::transaction(function () use (\$holiday, \$attributes, \$force) {
                    \$copy = Holiday::lockForUpdate()->findOrFail(\$holiday->id);
                    {$loop}
                });
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([]);
})->with([
    'a locked re-read after it in a while' => 'while ($force) { $copy->update($attributes); $copy = Holiday::lockForUpdate()->findOrFail($holiday->id); }',
]);
