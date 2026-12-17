<?php

use ClaudioDekker\LaravelGuardrails\Checks\Php\Database\NoUnlockedWrites;
use ClaudioDekker\LaravelGuardrails\Kind;
use ClaudioDekker\LaravelGuardrails\Testing\TestFile;

it('names its fix for each write it flags', function (string $write, string $message) {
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
                    {$write};
                });
            }

            protected function rename(Holiday \$holiday): void
            {
                \$holiday->save();
            }
        }
        PHP);

    expect($file->reports(new NoUnlockedWrites))->toBe([['line' => 13, 'message' => $message]]);
})->with([
    'the handed model' => ['$holiday->update($attributes)', 'Re-read [$holiday] with lockForUpdate() inside DB::transaction() and write that copy. If the work calls an outside service, guard it with Cache::lock() instead, so no row stays locked during the call.'],
    'the handed model through a helper' => ['$this->rename($holiday)', 'Re-read [$holiday] with lockForUpdate() inside DB::transaction() and write that copy. If the work calls an outside service, guard it with Cache::lock() instead, so no row stays locked during the call.'],
    'the handed model under another name' => ['$copy = $holiday; $copy->save()', 'Re-read [$holiday] with lockForUpdate() inside DB::transaction() and write that copy. If the work calls an outside service, guard it with Cache::lock() instead, so no row stays locked during the call.'],
    'a re-read with find()' => ['$fresh = Holiday::find($holiday->id); $fresh->update($attributes)', 'Re-read [$fresh] with lockForUpdate(): find() takes no lock.'],
    'a re-read with fresh()' => ['$fresh = $holiday->fresh(); $fresh->update($attributes)', 'Re-read [$fresh] with lockForUpdate(): fresh() takes no lock.'],
    'a re-read with a query' => ['$copy = Holiday::query()->whereKey($holiday->id)->firstOrFail(); $copy->update($attributes)', 'Re-read [$copy] with lockForUpdate(): firstOrFail() takes no lock.'],
    'a re-read written through a helper' => ['$fresh = $holiday->fresh(); $this->rename($fresh)', 'Re-read [$fresh] with lockForUpdate(): fresh() takes no lock.'],
    'a re-read written as it is read' => ['Holiday::find($holiday->id)->update($attributes)', 'Re-read [$holiday] with lockForUpdate(): find() takes no lock.'],
    'a re-read under a shared lock' => ['$copy = Holiday::query()->whereKey($holiday->id)->sharedLock()->firstOrFail(); $copy->update($attributes)', 'Use lockForUpdate() instead of sharedLock() before a write: two requests holding a shared lock that both write deadlock.'],
]);

it('names the transaction as the fix for a locked copy written outside one', function (string $write) {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/UpdateHoliday.php', <<<PHP
        <?php

        namespace App\Actions;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class UpdateHoliday
        {
            public function handle(Holiday \$holiday, array \$attributes): void
            {
                {$write};
            }
        }
        PHP);

    expect($file->reports(new NoUnlockedWrites))->toBe([
        ['line' => 12, 'message' => 'Move the locked re-read and the write inside DB::transaction(): outside one, the lock is released as soon as the read returns.'],
    ]);
})->with([
    'a locked re-read' => '$locked = Holiday::query()->whereKey($holiday->id)->lockForUpdate()->firstOrFail(); $locked->update($attributes)',
    'a locked copy a transaction returned' => '$locked = DB::transaction(fn () => Holiday::lockForUpdate()->findOrFail($holiday->id)); $locked->update($attributes)',
]);
