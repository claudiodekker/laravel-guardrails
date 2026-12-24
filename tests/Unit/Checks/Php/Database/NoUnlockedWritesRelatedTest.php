<?php

use ClaudioDekker\LaravelGuardrails\Checks\Php\Database\NoUnlockedWrites;
use ClaudioDekker\LaravelGuardrails\Kind;
use ClaudioDekker\LaravelGuardrails\Testing\TestFile;

it('names the handed model in the fix for a write on a record reached through it', function () {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/TranslateHoliday.php', appFile('App\Actions', <<<'PHP'
        class TranslateHoliday
        {
            public function handle(Holiday $holiday, string $locale, array $texts): void
            {
                $saved = $holiday->translation($locale) ?? $holiday->translations()->make(['locale' => $locale]);

                $saved->fill($texts)->save();
            }
        }
        PHP));

    expect($file->reports(new NoUnlockedWrites))->toBe([
        ['line' => 16, 'message' => 'Re-read [$holiday] with lockForUpdate() inside DB::transaction() and reach the record through that copy, so its lock protects the record.'],
    ]);
});

it('judges a record reached through a model by the lock on that model', function (string $body) {
    $file = fn (string $setup) => TestFile::of(Kind::SOURCE, 'app/Actions/EditHoliday.php', appFile('App\Actions', <<<PHP
        class EditHoliday
        {
            public function handle(Holiday \$holiday, array \$attributes): void
            {
                DB::transaction(function () use (\$holiday, \$attributes) {
                    {$setup}
                    {$body}
                });
            }
        }
        PHP));

    $lock = '$holiday = Holiday::query()->whereKey($holiday->id)->lockForUpdate()->firstOrFail();';

    expect($file('//')->lines(new NoUnlockedWrites))->toBe([16])
        ->and($file($lock)->lines(new NoUnlockedWrites))->toBe([]);
})->with([
    'a relation read as a property' => '$holiday->owner->update($attributes);',
    'a relation to one record, pushed' => '$holiday->owner->push();',
    'a relation without a return type' => '$holiday->items->first()->update($attributes);',
    'each record of a relation' => 'foreach ($holiday->items as $item) { $item->update($attributes); }',
    'each record of a queried relation' => 'foreach ($holiday->items()->get() as $item) { $item->update($attributes); }',
    'a record picked out of a relation' => '$item = $holiday->translations->firstWhere("locale", "en"); $item->save();',
    'a record picked by its key' => '$holiday->translations[0]->save();',
    'a record picked out of a relation in a variable' => '$items = $holiday->translations; $items->first()->save();',
    'a relation queried and read' => '$holiday->translations()->where("locale", "en")->first()->save();',
    'a method of the model' => '$holiday->translation("en")->update($attributes);',
    'a method of the model that returns another method\'s record' => '$holiday->firstTranslation()->update($attributes);',
    'a method of the model that returns the record through a callback' => '$holiday->cachedOwner()->update($attributes);',
]);

it('passes a write on a related record with a lock of its own', function (string $read) {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/EditHoliday.php', appFile('App\Actions', <<<PHP
        class EditHoliday
        {
            public function handle(Holiday \$holiday, array \$attributes): void
            {
                DB::transaction(function () use (\$holiday, \$attributes) {
                    {$read}->update(\$attributes);
                });
            }
        }
        PHP));

    expect($file->lines(new NoUnlockedWrites))->toBe([]);
})->with([
    'a locked query on the relation' => '$holiday->translations()->lockForUpdate()->first()',
    'a method of the model that locks it' => '$holiday->lockedTranslation()',
]);

it('passes a write through a model that is on no related record', function (string $body) {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/EditHoliday.php', appFile('App\Actions', <<<PHP
        class EditHoliday
        {
            public function handle(Holiday \$holiday, array \$attributes): void
            {
                {$body};
            }
        }
        PHP));

    expect($file->lines(new NoUnlockedWrites))->toBe([]);
})->with([
    'make() on a relation' => '$holiday->translations()->make($attributes)->save()',
    'create() on a relation' => '$holiday->translations()->create($attributes)->save()',
    'a replica' => '$holiday->replicate()->save()',
    'a replica of a related record' => '$holiday->owner->replicate()->save()',
    'a new record' => '$copy = new Holiday; $copy->save()',
    'a method of the model that creates one' => '$holiday->newTranslation("en")->save()',
    'a method of the model that creates one after a callback returns a related record' => '$holiday->newItem()->save()',
    'a method of the model that creates one from what a callback returns' => '$holiday->nextItem()->save()',
    'an update on a relation' => '$holiday->items()->update($attributes)',
    'a property no relation backs' => '$holiday->season->save()',
    'a property the model does not declare' => '$holiday->mood->save()',
    'a property an accessor backs' => '$holiday->label->save()',
]);

it('passes an item pushed on a collection, which saves nothing', function (string $body) {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/EditHoliday.php', appFile('App\Actions', <<<PHP
        class EditHoliday
        {
            public function handle(Holiday \$holiday, object \$item): void
            {
                {$body};
            }

            private function add(Holiday \$holiday, object \$item): void
            {
                \$holiday->items->push(\$item);
            }
        }
        PHP));

    expect($file->lines(new NoUnlockedWrites))->toBe([]);
})->with([
    'a relation' => '$holiday->translations->push($item)',
    'a relation without a return type' => '$holiday->items->push($item)',
    'a relation in a variable' => '$items = $holiday->items; $items->push($item)',
    'a relation queried and read' => '$holiday->items()->get()->push($item)',
    'a relation in a helper' => '$this->add($holiday, $item)',
]);

it('judges two methods of a model that return each other\'s record alike, whichever is read first', function (string $first, string $last) {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/EditHoliday.php', appFile('App\Actions', <<<PHP
        class EditHoliday
        {
            public function handle(Holiday \$holiday): void
            {
                \$holiday->{$first}()->save();
                \$holiday->{$last}()->save();
            }
        }
        PHP));

    expect($file->lines(new NoUnlockedWrites))->toBe([14, 15]);
})->with([
    'the one reading the relation first' => ['firstTranslation', 'otherTranslation'],
    'the one reading the relation last' => ['otherTranslation', 'firstTranslation'],
]);

it('answers within seconds for a model whose methods call each other along many paths', function () {
    $methods = array_map(
        fn (int $number) => sprintf('public function pick%d(): Holiday { return $this->pick%d() ?? $this->pick%d(); }', $number, $number + 1, $number + 2),
        range(1, 26),
    );

    $files = [
        'app/Actions/EditHoliday.php' => appFile('App\Actions', <<<'PHP'
            class EditHoliday
            {
                public function handle(Holiday $holiday): void
                {
                    $holiday->pick1()->save();
                }
            }
            PHP),
        'app/Models/Holiday.php' => sprintf(<<<'PHP'
            <?php

            namespace ClaudioDekker\LaravelGuardrails\Tests\Fixtures\Models;

            class Holiday extends \Illuminate\Database\Eloquent\Model
            {
                %s
                public function pick27(): Holiday { return $this->pick1(); }
                public function pick28(): Holiday { return new Holiday; }
            }
            PHP, implode("\n", $methods)),
    ];

    $startedAt = microtime(true);
    $lines = fileIn($files, 'app/Actions/EditHoliday.php')->lines(new NoUnlockedWrites);

    expect($lines)->toBe([])
        ->and(microtime(true) - $startedAt)->toBeLessThan(5);
});

it('reads a model from the project being judged before the file Composer loads', function () {
    $check = new NoUnlockedWrites;

    $action = appFile('App\Actions', <<<'PHP'
        class EditHoliday
        {
            public function handle(Holiday $holiday): void
            {
                $holiday->guide->save();
                $holiday->newTranslation('en')->save();
            }
        }
        PHP);

    $model = <<<'PHP'
        <?php

        namespace ClaudioDekker\LaravelGuardrails\Tests\Fixtures\Models;

        class Holiday extends \Illuminate\Database\Eloquent\Model
        {
            public function guide(): \Illuminate\Database\Eloquent\Relations\BelongsTo
            {
                return $this->belongsTo(HolidayOwner::class);
            }

            public function newTranslation(string $locale): HolidayTranslation
            {
                return $this->translations->firstWhere('locale', $locale);
            }

            public function translations(): \Illuminate\Database\Eloquent\Relations\HasMany
            {
                return $this->hasMany(HolidayTranslation::class);
            }
        }
        PHP;

    $loaded = fileIn(['app/Actions/EditHoliday.php' => $action], 'app/Actions/EditHoliday.php')->lines($check);
    $judged = fileIn(['app/Actions/EditHoliday.php' => $action, 'app/Models/Holiday.php' => $model], 'app/Actions/EditHoliday.php')->lines($check);

    expect($loaded)->toBe([])
        ->and($judged)->toBe([14, 15]);
});

it('flags a related record saved in a helper where the class hands over the unlocked model', function () {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/EditHoliday.php', appFile('App\Actions', <<<'PHP'
        class EditHoliday
        {
            public function handle(Holiday $holiday, array $attributes): void
            {
                DB::transaction(function () use ($holiday, $attributes) {
                    $locked = Holiday::query()->whereKey($holiday->id)->lockForUpdate()->firstOrFail();

                    $this->assign($attributes, holiday: $locked);
                    $this->assign(holiday: $holiday, attributes: $attributes);
                });
            }

            private function assign(array $attributes, Holiday $holiday): void
            {
                $holiday->owner->update($attributes);
            }
        }
        PHP));

    expect($file->lines(new NoUnlockedWrites))->toBe([18]);
});
