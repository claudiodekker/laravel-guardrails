<?php

use ClaudioDekker\LaravelGuardrails\Checks\Php\Database\NoUnlockedWrites;
use ClaudioDekker\LaravelGuardrails\Kind;
use ClaudioDekker\LaravelGuardrails\Testing\TestFile;

it('names the property in the fix for a write on the model a job keeps on it', function () {
    $file = TestFile::of(Kind::SOURCE, 'app/Jobs/PublishHoliday.php', <<<'PHP'
        <?php

        namespace App\Jobs;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Contracts\Queue\ShouldQueue;

        class PublishHoliday implements ShouldQueue
        {
            public function __construct(protected Holiday $holiday) {}

            public function handle(): void
            {
                $this->holiday->update(['published_at' => now()]);
            }
        }
        PHP);

    expect($file->reports(new NoUnlockedWrites))->toBe([
        ['line' => 14, 'message' => 'Re-read [$this->holiday] with lockForUpdate() inside DB::transaction() and write that copy. If the work calls an outside service, guard it with Cache::lock() instead, so no row stays locked during the call.'],
    ]);
});

it('fails each write on the model kept on a property', function (string $body) {
    $file = TestFile::of(Kind::SOURCE, 'app/Jobs/PublishHoliday.php', <<<PHP
        <?php

        namespace App\Jobs;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class PublishHoliday
        {
            public function __construct(protected Holiday \$holiday) {}

            public function handle(array \$attributes, object \$other): void
            {
                {$body}
            }

            protected function persist(Holiday \$holiday): void
            {
                \$holiday->save();
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([14]);
})->with([
    'delete' => '$this->holiday->delete();',
    'deleteQuietly' => '$this->holiday->deleteQuietly();',
    'forceDelete' => '$this->holiday->forceDelete();',
    'push' => '$this->holiday->push();',
    'save' => '$this->holiday->save();',
    'saveQuietly' => '$this->holiday->saveQuietly();',
    'update' => '$this->holiday->update($attributes);',
    'updateQuietly' => '$this->holiday->updateQuietly($attributes);',
    'save after fill' => '$this->holiday->fill($attributes)->save();',
    'touch after fill in its chain' => '$this->holiday->fill($attributes)->touch();',
    'touch after an attribute is set' => '$this->holiday->name = "Easter"; $this->holiday->touch();',
    'save under another name' => '$holiday = $this->holiday; $holiday->save();',
    'a method of the class that saves it' => '$this->persist($this->holiday);',
]);

it('names the read as unlocked for a write on a copy of the property re-read without a lock', function (string $body, string $message) {
    $file = TestFile::of(Kind::SOURCE, 'app/Jobs/PublishHoliday.php', <<<PHP
        <?php

        namespace App\Jobs;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class PublishHoliday
        {
            public function __construct(protected Holiday \$holiday) {}

            public function handle(array \$attributes, object \$other): void
            {
                {$body}
            }
        }
        PHP);

    expect($file->reports(new NoUnlockedWrites))->toBe([['line' => 14, 'message' => $message]]);
})->with([
    'fresh()' => ['$fresh = $this->holiday->fresh(); $fresh->update($attributes);', 'Re-read [$fresh] with lockForUpdate(): fresh() takes no lock.'],
    'a query on its key' => ['$copy = Holiday::query()->whereKey($this->holiday->id)->first(); $copy->update($attributes);', 'Re-read [$copy] with lockForUpdate(): first() takes no lock.'],
    'a query on the model itself' => ['$copy = Holiday::query()->whereKey($this->holiday)->first(); $copy->update($attributes);', 'Re-read [$copy] with lockForUpdate(): first() takes no lock.'],
    'a copy written as it is read' => ['$this->holiday->fresh()->update($attributes);', 'Re-read [$this->holiday] with lockForUpdate(): fresh() takes no lock.'],
    'a copy kept on the property' => ['$this->holiday = $this->holiday->fresh(); $this->holiday->update($attributes);', 'Re-read [$this->holiday] with lockForUpdate(): fresh() takes no lock.'],
]);

it('passes a write on a copy of the property re-read under a lock only inside the transaction', function (string $body, array $lines) {
    $file = TestFile::of(Kind::SOURCE, 'app/Jobs/PublishHoliday.php', <<<PHP
        <?php

        namespace App\Jobs;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class PublishHoliday
        {
            public function __construct(protected Holiday \$holiday) {}

            public function handle(array \$attributes, object \$other): void
            {
                {$body}
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites(lockHelpers: ['lockedCopy'])))->toBe($lines);
})->with([
    'a locked query' => ['DB::transaction(function () { $locked = Holiday::query()->whereKey($this->holiday->id)->lockForUpdate()->firstOrFail(); $locked->save(); });', []],
    'a lock helper' => ['DB::transaction(function () { $locked = $this->holiday->lockedCopy(); $locked->save(); });', []],
    'a locked copy kept on the property' => ['DB::transaction(function () { $this->holiday = Holiday::query()->whereKey($this->holiday->id)->lockForUpdate()->firstOrFail(); $this->holiday->save(); });', []],
    'a locked query outside a transaction' => ['$locked = Holiday::query()->whereKey($this->holiday->id)->lockForUpdate()->firstOrFail(); $locked->save();', [14]],
    'a write before the re-read' => ['DB::transaction(function () { $this->holiday->save(); $this->holiday = Holiday::query()->whereKey($this->holiday->id)->lockForUpdate()->firstOrFail(); });', [14]],
]);

it('passes a write that is not one on the model kept on the property', function (string $body) {
    $file = TestFile::of(Kind::SOURCE, 'app/Jobs/PublishHoliday.php', <<<PHP
        <?php

        namespace App\Jobs;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class PublishHoliday
        {
            public function __construct(protected Holiday \$holiday) {}

            public function handle(array \$attributes, object \$other): void
            {
                {$body}
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([]);
})->with([
    'increment' => '$this->holiday->increment("days");',
    'decrement' => '$this->holiday->decrement("days");',
    'touch alone' => '$this->holiday->touch();',
    'a query through a relation' => '$this->holiday->items()->update($attributes);',
    'a property of the same name on another object' => '$other->holiday->save();',
    'a new record kept on the property' => '$this->holiday = new Holiday; $this->holiday->save();',
]);

it('flags a write on the property in a private or protected method once, inside it', function (string $visibility) {
    $file = TestFile::of(Kind::SOURCE, 'app/Jobs/PublishHoliday.php', <<<PHP
        <?php

        namespace App\Jobs;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class PublishHoliday
        {
            public function __construct(protected Holiday \$holiday) {}

            public function handle(): void
            {
                \$this->publish();
                \$this->publish();
            }

            {$visibility} function publish(): void
            {
                \$this->holiday->save();
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([20]);
})->with(['private', 'protected']);

it('judges a declared property nothing in the class assigns by its type', function (string $type, array $lines) {
    $file = TestFile::of(Kind::SOURCE, 'app/Livewire/EditHoliday.php', <<<PHP
        <?php

        namespace App\Jobs;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class EditHoliday
        {
            public {$type} \$holiday;

            public function save(): void
            {
                \$this->holiday->save();
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe($lines);
})->with([
    'a model' => ['Holiday', [14]],
    'a nullable model' => ['?Holiday', [14]],
    'a class that is no model' => ['\ArrayObject', []],
    'no type' => ['', []],
]);

it('passes a write on a promoted property typed as a class that is no model', function () {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/ForgetHolidays.php', <<<'PHP'
        <?php

        namespace App\Actions;

        use Illuminate\Contracts\Cache\Repository;

        class ForgetHolidays
        {
            public function __construct(protected Repository $cache) {}

            public function handle(): void
            {
                $this->cache->delete('holidays');
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([]);
});

it('fails a write on a property a method assigns the model it was handed', function (string $method, string $assignment) {
    $file = TestFile::of(Kind::SOURCE, 'app/Livewire/EditHoliday.php', <<<PHP
        <?php

        namespace App\Jobs;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class EditHoliday
        {
            protected ?Holiday \$holiday = null;

            public function {$method}(Holiday \$holiday): void
            {
                {$assignment};
            }

            public function save(): void
            {
                \$this->holiday->save();
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([19]);
})->with([
    'the constructor' => ['__construct', '$this->holiday = $holiday'],
    'mount()' => ['mount', '$this->holiday = $holiday'],
    'a model with its relations loaded' => ['mount', '$this->holiday = $holiday->load("items")'],
]);

it('passes a write on a property the class fills only with records it creates or locks', function (string $assignment) {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/CopyHoliday.php', <<<PHP
        <?php

        namespace App\Jobs;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class CopyHoliday
        {
            protected Holiday \$holiday;

            public function handle(Holiday \$holiday): void
            {
                DB::transaction(function () use (\$holiday) {
                    {$assignment};

                    \$this->rename();
                });
            }

            protected function rename(): void
            {
                \$this->holiday->update(['name' => 'Easter']);
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([]);
})->with([
    'a created record' => ['$this->holiday = Holiday::create(["parent_id" => $holiday->id])'],
    'a locked copy' => ['$this->holiday = Holiday::query()->whereKey($holiday->id)->lockForUpdate()->firstOrFail()'],
    'a locked copy under the name of the parameter' => ['$holiday = Holiday::query()->whereKey($holiday->id)->lockForUpdate()->firstOrFail(); $this->holiday = $holiday'],
]);

it('passes a write on a property not typed as a model, though it is assigned the handed model', function () {
    $file = TestFile::of(Kind::SOURCE, 'app/Livewire/EditHoliday.php', <<<'PHP'
        <?php

        namespace App\Jobs;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class EditHoliday
        {
            protected $holiday;

            public function save(Holiday $holiday): void
            {
                $this->holiday = $holiday;
                $this->holiday->save();
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([]);
});

it('explains that a model on a property is checked', function () {
    expect((new NoUnlockedWrites)->explanation())
        ->toContain('A model on a property, such as a job\'s $this->holiday, is checked too.')
        ->toContain('A model handed to another class is not seen.');
});
