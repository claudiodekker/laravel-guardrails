<?php

use ClaudioDekker\LaravelGuardrails\Checks\Php\Database\NoUnlockedWrites;
use ClaudioDekker\LaravelGuardrails\Kind;
use ClaudioDekker\LaravelGuardrails\Testing\TestFile;

it('fails each write on the model a public method was handed', function (string $write) {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/UpdateHoliday.php', <<<PHP
        <?php

        namespace App\Actions;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class UpdateHoliday
        {
            public function handle(array \$attributes, Holiday \$holiday): Holiday
            {
                return DB::transaction(function () use (\$holiday, \$attributes) {
                    {$write};

                    return \$holiday;
                });
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([13]);
})->with([
    'delete' => '$holiday->delete()',
    'deleteQuietly' => '$holiday->deleteQuietly()',
    'forceDelete' => '$holiday->forceDelete()',
    'push' => '$holiday->push()',
    'save' => '$holiday->save()',
    'saveQuietly' => '$holiday->saveQuietly()',
    'update' => '$holiday->update($attributes)',
    'updateQuietly' => '$holiday->updateQuietly($attributes)',
    'save after fill' => '$holiday->fill($attributes)->save()',
    'save after forceFill' => '$holiday->forceFill($attributes)->save()',
    'save after setAttribute' => '$holiday->setAttribute(\'name\', \'Easter\')->save()',
    'save after load' => '$holiday->load(\'items\')->save()',
    'save after loadMissing' => '$holiday->loadMissing(\'items\')->save()',
    'save through the nullsafe operator' => '$holiday?->save()',
    'save after fill through the nullsafe operator' => '$holiday?->fill($attributes)->save()',
]);

it('passes a write on the handed model that is one atomic statement', function (string $write) {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/BookHoliday.php', <<<PHP
        <?php

        namespace App\Actions;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;

        class BookHoliday
        {
            public function handle(Holiday \$holiday): void
            {
                {$write};
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([]);
})->with([
    'decrement' => '$holiday->decrement(\'days\')',
    'increment' => '$holiday->increment(\'days\')',
    'touch' => '$holiday->touch()',
]);

it('fails a write on a parameter typed as any Eloquent model', function (string $type) {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/DeleteHoliday.php', <<<PHP
        <?php

        namespace App\Actions;

        class DeleteHoliday
        {
            public function handle({$type} \$holiday): void
            {
                \$holiday->delete();
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([9]);
})->with([
    'a model' => '\ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday',
    'a nullable model' => '?\ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday',
    'the base model' => '\Illuminate\Database\Eloquent\Model',
]);

it('fails handing the model to a method of the same class that writes it, through any number of helpers', function () {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/RenameHoliday.php', <<<'PHP'
        <?php

        namespace App\Actions;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class RenameHoliday
        {
            protected function forward(Holiday $holiday, string $name): void
            {
                $this->rename($name, $holiday);
            }

            public function handle(Holiday $holiday, string $name, Renamer $renamer): void
            {
                DB::transaction(function () use ($holiday, $name, $renamer) {
                    $this->rename($name, $holiday);
                    $this->touchParent($holiday, $holiday->parent);
                    $renamer->rename($name, $holiday);
                    $rename = $this->rename(...);
                });
            }

            public function again(Holiday $holiday, string $name): void
            {
                $this->forward($holiday, $name);
            }

            protected function rename(string $name, Holiday $holiday): void
            {
                $holiday->setAttribute('name', $name)->save();
            }

            protected function touchParent(Holiday $holiday, Holiday $parent): void
            {
                $parent->save();
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([18, 27]);
});

it('judges a method of the same class called statically as one called on the instance', function (string $call, array $lines) {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/RenameHoliday.php', <<<PHP
        <?php

        namespace App\Actions;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class RenameHoliday
        {
            public function handle(Holiday \$holiday, string \$name): void
            {
                DB::transaction(function () use (\$holiday, \$name) {
                    {$call}(\$name, \$holiday);
                });
            }

            protected static function rename(string \$name, Holiday \$holiday): void
            {
                \$holiday->update(['name' => \$name]);
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe($lines);
})->with([
    'self::' => ['self::rename', [13]],
    'static::' => ['static::rename', [13]],
    'a method of another class' => ['Renamer::rename', []],
]);

it('passes a write on a copy re-read under a lock inside the transaction', function (string $read) {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/UpdateHoliday.php', <<<PHP
        <?php

        namespace App\Actions;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class UpdateHoliday
        {
            public function handle(Holiday \$holiday, array \$attributes): Holiday
            {
                return DB::transaction(function () use (\$holiday, \$attributes) {
                    \$locked = {$read};
                    \$locked->update(\$attributes);

                    return \$locked;
                });
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([]);
})->with([
    'lockForUpdate' => 'Holiday::query()->whereKey($holiday->id)->lockForUpdate()->firstOrFail()',
    'lock' => 'Holiday::query()->lock()->findOrFail($holiday->getKey())',
    'a lock as the first call' => 'Holiday::lockForUpdate()->findOrFail($holiday->id)',
]);

it('passes a method of the same class that writes a copy re-read under a lock inside the transaction', function (string $transaction) {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/RenameHoliday.php', <<<PHP
        <?php

        namespace App\Actions;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class RenameHoliday
        {
            public function handle(Holiday \$holiday, string \$name): void
            {
                {$transaction}(function () use (\$holiday, \$name) {
                    \$holiday = Holiday::query()->whereKey(\$holiday->id)->lockForUpdate()->firstOrFail();

                    \$this->rename(\$name, \$holiday);
                });
            }

            protected function rename(string \$name, Holiday \$holiday): void
            {
                \$holiday->update(['name' => \$name]);
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([]);
})->with([
    'DB::transaction()' => 'DB::transaction',
    'a transaction on a named connection' => 'DB::connection(\'tenant\')->transaction',
]);

it('fails a write on a copy re-read without a lock', function (string $read) {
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
                    \$fresh = Holiday::findSole(\$holiday->id);
                    \$fresh->fill(\$attributes)->save();
                    \$this->rename(\$fresh);
                });
            }

            protected function rename(Holiday \$holiday): void
            {
                \$holiday->forceFill(['name' => 'Easter'])->save();
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([14, 15]);
})->with([
    'find()' => 'Holiday::find($holiday->id)',
    'findOrFail() on its key' => 'Holiday::findOrFail($holiday->getKey())',
    'a query on its key' => 'Holiday::query()->whereKey($holiday)->firstOrFail()',
    'fresh()' => '$holiday->fresh()',
    'fresh() through the nullsafe operator' => '$holiday?->fresh()',
    'find() on a key read through the nullsafe operator' => 'Holiday::find($holiday?->id)',
    'the model under another name' => '$holiday',
]);

it('fails a write on a copy re-read under a lock outside a transaction', function () {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/UpdateHoliday.php', <<<'PHP'
        <?php

        namespace App\Actions;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class UpdateHoliday
        {
            public function handle(Holiday $holiday, array $attributes): void
            {
                $locked = Holiday::query()->whereKey($holiday->id)->lockForUpdate()->firstOrFail();
                $locked->update($attributes);
                $this->rename($locked);
                DB::transaction(fn () => $this->rename($locked));
            }

            protected function rename(Holiday $holiday): void
            {
                $holiday->update(['name' => 'Easter']);
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([13, 14]);
});

it('judges a write on a chain of calls as it judges a copy assigned to a variable', function (string $write, array $lines) {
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
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe($lines);
})->with([
    'a re-read without a lock' => ['Holiday::find($holiday->id)->update($attributes)', [13]],
    'fresh()' => ['$holiday->fresh()->update($attributes)', [13]],
    'a re-read under a lock' => ['Holiday::query()->whereKey($holiday->id)->lockForUpdate()->firstOrFail()->update($attributes)', []],
    'a replica' => ['$holiday->replicate()->save()', []],
    'a model of another query' => ['Holiday::query()->where(\'name\', \'Easter\')->firstOrFail()->update($attributes)', []],
]);

it('fails a write on the handed model before it is re-read under a lock', function () {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/UpdateHoliday.php', <<<'PHP'
        <?php

        namespace App\Actions;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class UpdateHoliday
        {
            public function handle(Holiday $holiday, array $attributes): void
            {
                DB::transaction(function () use ($holiday, $attributes) {
                    $holiday->update($attributes);
                    $holiday = Holiday::query()->whereKey($holiday->id)->lockForUpdate()->firstOrFail();
                    $holiday->update($attributes);
                });
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([13]);
});

it('passes a copy from a lock helper the check is given inside a transaction, and fails it outside one', function () {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/UpdateHoliday.php', <<<'PHP'
        <?php

        namespace App\Actions;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class UpdateHoliday
        {
            public function handle(Holiday $holiday, array $attributes): void
            {
                DB::transaction(function () use ($holiday, $attributes) {
                    $locked = $holiday->lockedCopy();
                    $locked->update($attributes);
                });

                $outside = $holiday->lockedCopy();
                $outside->update($attributes);
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites(lockHelpers: ['lockedCopy'])))->toBe([18]);
});

it('passes a write on what a method of the model it does not know returns, as on a relation', function () {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/UpdateHoliday.php', <<<'PHP'
        <?php

        namespace App\Actions;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;

        class UpdateHoliday
        {
            public function handle(Holiday $holiday, array $attributes): void
            {
                $locked = $holiday->lockedCopy();
                $locked->update($attributes);
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([]);
});

it('passes a write on a model the method makes itself', function (string $make) {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/CopyHoliday.php', <<<PHP
        <?php

        namespace App\Actions;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;

        class CopyHoliday
        {
            public function handle(Holiday \$holiday): Holiday
            {
                \$copy = {$make};
                \$copy->update(['name' => \$holiday->name]);

                return \$copy;
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([]);
})->with([
    'new' => 'new Holiday',
    'create()' => 'Holiday::create([\'parent_id\' => $holiday->id])',
    'replicate()' => '$holiday->replicate()',
    'a related record created through it' => '$holiday->items()->create([\'name\' => \'Easter\'])',
    'a new record associated with it' => '(new Holiday)->parent()->associate($holiday)',
]);

it('passes a write called on a query or a relation, which writes in one statement and reads no copy first', function (string $write) {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/ApproveHoliday.php', <<<PHP
        <?php

        namespace App\Actions;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class ApproveHoliday
        {
            public function handle(Holiday \$holiday): void
            {
                DB::transaction(function () use (\$holiday) {
                    {$write};
                });
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([]);
})->with([
    'an update on a relation' => '$holiday->items()->update([\'name\' => \'Easter\'])',
    'a delete on a relation' => '$holiday->domains()->delete()',
    'an update on a query on its key' => 'Holiday::whereKey($holiday->id)->where(\'status\', \'pending\')->update([\'status\' => \'approved\'])',
    'a relation held in a variable' => '$items = $holiday->items(); $items->delete()',
]);

it('passes a write on a parameter that is not an Eloquent model', function (string $type) {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/UpdateCalendar.php', <<<PHP
        <?php

        namespace App\Actions;

        class UpdateCalendar
        {
            public function handle({$type} \$calendar): void
            {
                \$calendar->update();
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([]);
})->with([
    'a class' => '\ArrayObject',
    'a class that does not exist' => 'Calendar',
    'a builtin type' => 'object',
    'a union type' => '\ArrayObject|\ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday',
]);

it('skips a parameter whose model cannot be loaded, and still judges the rest of the file', function () {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/DeleteHoliday.php', <<<'PHP'
        <?php

        namespace App\Actions;

        use ClaudioDekker\LaravelGuardrails\Tests\Fixtures\Models\UnloadableHoliday;
        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;

        class DeleteHoliday
        {
            public function handle(UnloadableHoliday $broken, Holiday $holiday): void
            {
                $broken->delete();
                $holiday->delete();
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([13]);
});

it('passes a write it cannot name, on a method or variable named at runtime', function (string $write) {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/UpdateHoliday.php', <<<PHP
        <?php

        namespace App\Actions;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class UpdateHoliday
        {
            public function handle(Holiday \$holiday, string \$method, string \$name): void
            {
                DB::transaction(function () use (\$holiday, \$method, \$name) {
                    {$write};
                });
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([]);
})->with([
    'a method named at runtime' => '$holiday->{$method}()',
    'a variable named at runtime' => '$$name->save()',
    'a lock named at runtime' => '$copy = $holiday->{$method}()',
]);

it('reads only the source code', function (Kind $kind, array $lines) {
    $file = TestFile::of($kind, 'app/Actions/DeleteHoliday.php', <<<'PHP'
        <?php

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;

        class DeleteHoliday
        {
            public function handle(Holiday $holiday): void
            {
                $holiday->delete();
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe($lines);
})->with([
    'source code' => [Kind::SOURCE, [9]],
    'a test' => [Kind::TESTS, []],
]);

it('fails a write on a copy re-read with findSole()', function () {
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
                    \$fresh = Holiday::findSole(\$holiday->id);
                    \$fresh->update(\$attributes);
                });
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([14]);
});
