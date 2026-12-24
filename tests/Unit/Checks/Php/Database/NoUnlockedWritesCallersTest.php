<?php

use ClaudioDekker\LaravelGuardrails\Checks\Php\Database\NoUnlockedWrites;

it('judges an Action that saves a related record of the handed model at its callers', function () {
    $files = [
        'app/Actions/TranslateHoliday.php' => appFile('App\Actions', <<<'PHP'
            class TranslateHoliday
            {
                public function handle(Holiday $holiday, string $locale, array $texts): void
                {
                    $saved = $holiday->translation($locale) ?? $holiday->translations()->make(['locale' => $locale]);

                    $saved->fill($texts)->save();
                }
            }
            PHP),
        'app/Actions/UpdateHoliday.php' => appFile('App\Actions', <<<'PHP'
            class UpdateHoliday
            {
                public function __construct(protected TranslateHoliday $translateHoliday) {}

                public function handle(Holiday $holiday, string $locale, array $texts): void
                {
                    DB::transaction(function () use ($holiday, $locale, $texts): void {
                        $locked = Holiday::query()->whereKey($holiday->id)->lockForUpdate()->firstOrFail();

                        $this->translateHoliday->handle($locked, $locale, $texts);
                    });
                }
            }
            PHP),
        'app/Http/Controllers/HolidayController.php' => appFile('App\Http\Controllers', <<<'PHP'
            class HolidayController
            {
                public function update(Holiday $holiday, TranslateHoliday $translateHoliday): void
                {
                    $translateHoliday->handle($holiday, 'en', []);
                }
            }
            PHP),
    ];

    $action = fileIn($files, 'app/Actions/TranslateHoliday.php')->reports(new NoUnlockedWrites);
    $caller = fileIn($files, 'app/Actions/UpdateHoliday.php')->reports(new NoUnlockedWrites);
    $controller = fileIn($files, 'app/Http/Controllers/HolidayController.php')->reports(new NoUnlockedWrites);

    expect($action)->toBe([])
        ->and($caller)->toBe([])
        ->and($controller)->toBe([
            ['line' => 14, 'message' => 'Hand TranslateHoliday::handle() a copy of [$holiday] re-read with lockForUpdate() inside DB::transaction(): TranslateHoliday::handle() takes no lock of its own.'],
        ]);
});

it('flags an Action at its own save, and not its callers, when none hands it a locked copy', function (array $callers) {
    $files = ['app/Actions/TranslateHoliday.php' => translateHoliday(), ...$callers];
    $flagged = [];

    foreach (array_keys($callers) as $caller) {
        array_push($flagged, ...fileIn($files, $caller)->lines(new NoUnlockedWrites));
    }

    expect(fileIn($files, 'app/Actions/TranslateHoliday.php')->lines(new NoUnlockedWrites))->toBe([14])
        ->and($flagged)->toBe([]);
})->with([
    'no caller' => [fn () => []],
    'a caller handing over an unlocked model' => [fn () => ['app/Actions/UpdateHoliday.php' => updateHoliday('$holiday')]],
    'a caller creating the record' => [fn () => ['app/Actions/UpdateHoliday.php' => updateHoliday('Holiday::create($texts)')]],
    'a caller handing over a replica of the locked copy' => [fn () => ['app/Actions/UpdateHoliday.php' => updateHoliday('$locked->replicate()')]],
    'a caller it cannot follow' => [fn () => ['app/Actions/UpdateHoliday.php' => updateHoliday('$change->record')]],
    'a caller in a test handing over a locked copy' => [fn () => ['tests/UpdateHoliday.php' => updateHoliday()]],
    'a caller that does not parse' => [fn () => ['app/Actions/UpdateHoliday.php' => str_replace('class UpdateHoliday', 'class class', updateHoliday())]],
]);

it('excuses an Action once a caller hands it a record under a lock', function (string $body) {
    $files = [
        'app/Actions/TranslateHoliday.php' => translateHoliday(),
        'app/Actions/UpdateHoliday.php' => appFile('App\Actions', <<<PHP
            class UpdateHoliday
            {
                public function handle(TranslateHoliday \$translateHoliday, int \$id): void
                {
                    DB::transaction(function () use (\$translateHoliday, \$id) {
                        {$body}
                    });
                }

                private function translate(Holiday \$holiday, TranslateHoliday \$translateHoliday): void
                {
                    \$translateHoliday->handle(\$holiday);
                }
            }
            PHP),
    ];

    expect(fileIn($files, 'app/Actions/TranslateHoliday.php')->lines(new NoUnlockedWrites))->toBe([]);
})->with([
    'a locked copy' => '$translateHoliday->handle(Holiday::query()->lockForUpdate()->find($id));',
    'a locked copy by name' => '$translateHoliday->handle(texts: [], holiday: Holiday::query()->lockForUpdate()->find($id));',
    'a locked copy through a helper' => '$this->translate(translateHoliday: $translateHoliday, holiday: Holiday::query()->lockForUpdate()->find($id));',
    'each of a locked collection' => 'foreach (Holiday::query()->lockForUpdate()->get() as $locked) { $translateHoliday->handle($locked); }',
    'each of a locked collection filtered again' => '$locked = Holiday::query()->lockForUpdate()->get(); foreach ($locked->where("open", true) as $open) { $translateHoliday->handle($open); }',
    'a pick from a locked collection' => '$locked = Holiday::query()->lockForUpdate()->get(); $translateHoliday->handle($locked->firstWhere("id", $id));',
    'a pick from a locked collection keyed again' => '$locked = Holiday::query()->lockForUpdate()->get(); $locked = $locked->keyBy("id"); $translateHoliday->handle($locked->get($id));',
    'a locked collection keyed again in a loop' => '$locked = Holiday::query()->lockForUpdate()->get(); foreach ([1, 2] as $key) { $locked = $locked->keyBy("id"); $translateHoliday->handle($locked->get($key)); }',
    'an index of a locked collection keyed again' => '$locked = Holiday::query()->lockForUpdate()->get(); $locked = $locked->keyBy("id"); $translateHoliday->handle($locked[$id]);',
]);

it('judges what a caller hands to an Action another caller hands a locked copy', function (string $handed, array $lines) {
    $files = [
        'app/Actions/TranslateHoliday.php' => translateHoliday(),
        'app/Actions/UpdateHoliday.php' => updateHoliday(),
        'app/Jobs/PublishHoliday.php' => appFile('App\Jobs', <<<PHP
            class PublishHoliday
            {
                public function __construct(protected Holiday \$holiday, protected TranslateHoliday \$translateHoliday) {}

                public function handle(Holiday \$parameter, object \$change, int \$id): void
                {
                    DB::transaction(function () use (\$parameter, \$change, \$id) {
                        {$handed}
                    });
                }

                protected function translate(Holiday \$holiday): void
                {
                    \$this->translateHoliday->handle(\$holiday);
                }
            }
            PHP),
    ];

    expect(fileIn($files, 'app/Jobs/PublishHoliday.php')->lines(new NoUnlockedWrites))->toBe($lines);
})->with([
    'a locked copy' => ['$locked = Holiday::query()->lockForUpdate()->find($id); $this->translateHoliday->handle($locked);', []],
    'a pick from a locked collection' => ['$locked = Holiday::query()->lockForUpdate()->get(); $this->translateHoliday->handle($locked->firstWhere("id", $id));', []],
    'a pick from a locked collection keyed again' => ['$locked = Holiday::query()->lockForUpdate()->get(); $locked = $locked->keyBy("id"); $this->translateHoliday->handle($locked[$id]);', []],
    'a locked copy through a helper' => ['$this->translate(Holiday::query()->lockForUpdate()->find($id));', []],
    'a created record' => ['$this->translateHoliday->handle(Holiday::create([]));', []],
    'a new record' => ['$this->translateHoliday->handle(new Holiday);', []],
    'a value of a plan' => ['$this->translateHoliday->handle($change->record);', []],
    'a value of a plan it loops over' => ['foreach ($change->rows as $row) { $this->translateHoliday->handle($row->record); }', []],
    'a parameter' => ['$this->translateHoliday->handle($parameter);', [17]],
    'a parameter by name' => ['$this->translateHoliday->handle(texts: [], holiday: $parameter);', [17]],
    'a parameter through a helper' => ['$this->translate($parameter);', [17]],
    'a property' => ['$this->translateHoliday->handle($this->holiday);', [17]],
    'a copy read by a query' => ['$this->translateHoliday->handle(Holiday::find($id));', [17]],
    'a copy read by the parameter' => ['$copy = $parameter->fresh(); $this->translateHoliday->handle($copy);', [17]],
    'a pick from an unlocked collection' => ['$all = Holiday::query()->get(); $this->translateHoliday->handle($all->firstWhere("id", $id));', [17]],
    'a copy under a shared lock' => ['$copy = Holiday::query()->sharedLock()->find($id); $this->translateHoliday->handle($copy);', [17]],
    'a copy a transaction returned' => ['$copy = DB::transaction(fn () => Holiday::query()->lockForUpdate()->find($id)); $this->translateHoliday->handle($copy);', [17]],
]);

it('flags a copy locked and handed over outside a transaction, and does not excuse the Action for it', function () {
    $caller = appFile('App\Jobs', <<<'PHP'
        class PublishHoliday
        {
            public function handle(TranslateHoliday $translateHoliday, int $id): void
            {
                $locked = Holiday::query()->lockForUpdate()->find($id);

                $translateHoliday->handle($locked);
            }
        }
        PHP);

    $files = ['app/Actions/TranslateHoliday.php' => translateHoliday(), 'app/Jobs/PublishHoliday.php' => $caller];
    $excused = [...$files, 'app/Actions/UpdateHoliday.php' => updateHoliday()];

    expect(fileIn($files, 'app/Actions/TranslateHoliday.php')->lines(new NoUnlockedWrites))->toBe([14])
        ->and(fileIn($excused, 'app/Jobs/PublishHoliday.php')->reports(new NoUnlockedWrites))->toBe([
            ['line' => 16, 'message' => 'Hand TranslateHoliday::handle() a copy of [$locked] re-read with lockForUpdate() inside DB::transaction(): TranslateHoliday::handle() takes no lock of its own.'],
        ]);
});

it('finds the Action through each way a class holds it', function (string $members, string $call, array $lines) {
    $files = [
        'app/Actions/TranslateHoliday.php' => translateHoliday(),
        'app/Actions/UpdateHoliday.php' => updateHoliday(),
        'app/Actions/RenameHoliday.php' => "<?php\n\nnamespace App\\Actions;\n\nclass RenameHoliday extends TranslateHoliday {}\n",
        'app/Actions/Translates.php' => "<?php\n\nnamespace App\\Actions;\n\ninterface Translates { public function handle(object \$holiday): void; }\n",
        'app/Actions/BrokenHoliday.php' => "<?php\n\nnamespace App\\Actions;\n\nclass BrokenHoliday extends\n",
        'app/Actions/NameHoliday.php' => str_replace(['TranslateHoliday', 'function handle'], ['NameHoliday', 'function __invoke'], translateHoliday()),
        'app/Actions/InvokeHoliday.php' => appFile('App\Actions', <<<'PHP'
            class InvokeHoliday
            {
                public function handle(NameHoliday $nameHoliday, int $id): void
                {
                    DB::transaction(fn () => $nameHoliday(Holiday::query()->lockForUpdate()->find($id)));
                }
            }
            PHP),
        'app/Http/Controllers/HolidayController.php' => appFile('App\Http\Controllers', <<<PHP
            class HolidayController
            {
                {$members}

                public function update(Holiday \$holiday, TranslateHoliday \$parameter): void
                {
                    {$call};
                }
            }
            PHP),
    ];

    expect(fileIn($files, 'app/Http/Controllers/HolidayController.php')->lines(new NoUnlockedWrites))->toBe($lines);
})->with([
    'a typed property' => ['protected TranslateHoliday $translate;', '$this->translate->handle($holiday)', [16]],
    'a promoted property' => ['public function __construct(protected TranslateHoliday $translate) {}', '$this->translate->handle($holiday)', [16]],
    'a parameter' => ['', '$parameter->handle($holiday)', [16]],
    'a variable assigned new' => ['', '$translate = new TranslateHoliday; $translate->handle($holiday)', [16]],
    'a variable assigned app()' => ['', '$translate = app(TranslateHoliday::class); $translate->handle($holiday)', [16]],
    'new' => ['', '(new TranslateHoliday)->handle($holiday)', [16]],
    'app()' => ['', 'app(TranslateHoliday::class)->handle($holiday)', [16]],
    'resolve()' => ['', 'resolve(TranslateHoliday::class)->handle($holiday)', [16]],
    'a static call' => ['', 'TranslateHoliday::handle($holiday)', [16]],
    'an invoked property' => ['protected \App\Actions\NameHoliday $name;', '($this->name)($holiday)', [16]],
    'an invoked variable' => ['', '$name = new \App\Actions\NameHoliday; $name($holiday)', [16]],
    'a class that inherits the method' => ['', 'app(\App\Actions\RenameHoliday::class)->handle($holiday)', [16]],
    'an interface' => ['protected \App\Actions\Translates $translate;', '$this->translate->handle($holiday)', []],
    'an untyped property' => ['protected $translate;', '$this->translate->handle($holiday)', []],
    'a class that is not there' => ['protected \App\Actions\MissingHoliday $translate;', '$this->translate->handle($holiday)', []],
    'a class that does not parse' => ['protected \App\Actions\BrokenHoliday $translate;', '$this->translate->handle($holiday)', []],
]);

it('finds the method in the parent class or trait that declares it', function (string $declaration, string $use) {
    $files = [
        'app/Actions/SavesHoliday.php' => appFile('App\Actions', <<<PHP
            {$declaration}
            {
                public function handle(Holiday \$holiday): void
                {
                    \$holiday->save();
                }
            }
            PHP),
        'app/Actions/TranslateHoliday.php' => "<?php\n\nnamespace App\\Actions;\n\n{$use}\n",
        'app/Actions/UpdateHoliday.php' => updateHoliday(),
        'app/Actions/RenameHoliday.php' => str_replace('UpdateHoliday', 'RenameHoliday', updateHoliday('$holiday')),
    ];

    expect(fileIn($files, 'app/Actions/SavesHoliday.php')->lines(new NoUnlockedWrites))->toBe([])
        ->and(fileIn($files, 'app/Actions/RenameHoliday.php')->lines(new NoUnlockedWrites))->toBe([19]);
})->with([
    'a parent class' => ['abstract class SavesHoliday', 'class TranslateHoliday extends SavesHoliday {}'],
    'a trait' => ['trait SavesHoliday', 'class TranslateHoliday { use SavesHoliday; }'],
]);

it('follows the model through a chain of classes', function () {
    $files = [
        'app/Actions/TranslateHoliday.php' => translateHoliday(),
        'app/Actions/UpdateHoliday.php' => appFile('App\Actions', <<<'PHP'
            class UpdateHoliday
            {
                public function __construct(protected TranslateHoliday $translateHoliday) {}

                public function handle(Holiday $holiday): void
                {
                    $this->translateHoliday->handle($holiday);
                }
            }
            PHP),
        'app/Actions/PlanHoliday.php' => appFile('App\Actions', <<<'PHP'
            class PlanHoliday
            {
                public function handle(UpdateHoliday $updateHoliday, int $id): void
                {
                    DB::transaction(fn () => $updateHoliday->handle(Holiday::query()->lockForUpdate()->find($id)));
                }
            }
            PHP),
        'app/Http/Controllers/HolidayController.php' => appFile('App\Http\Controllers', <<<'PHP'
            class HolidayController
            {
                public function update(\App\Actions\UpdateHoliday $updateHoliday, Holiday $holiday): void
                {
                    $updateHoliday->handle($holiday);
                }
            }
            PHP),
    ];

    $lines = array_map(fn (string $path) => fileIn($files, $path)->lines(new NoUnlockedWrites), array_keys($files));

    expect($lines)->toBe([[], [], [], [14]]);
});

it('ends the search among classes that call each other in a circle', function (string $handed, array $lines) {
    $files = [
        'app/Actions/OpenHoliday.php' => appFile('App\Actions', <<<'PHP'
            class OpenHoliday
            {
                public function handle(Holiday $holiday, CloseHoliday $closeHoliday): void
                {
                    $closeHoliday->handle($holiday, $this);
                }
            }
            PHP),
        'app/Actions/CloseHoliday.php' => appFile('App\Actions', <<<'PHP'
            class CloseHoliday
            {
                public function handle(Holiday $holiday, OpenHoliday $openHoliday): void
                {
                    $openHoliday->handle($holiday, $this);
                    $holiday->save();
                }
            }
            PHP),
        'app/Actions/PlanHoliday.php' => appFile('App\Actions', <<<PHP
            class PlanHoliday
            {
                public function handle(OpenHoliday \$openHoliday, CloseHoliday \$closeHoliday, int \$id): void
                {
                    DB::transaction(fn () => \$openHoliday->handle({$handed}, \$closeHoliday));
                }
            }
            PHP),
    ];

    $flagged = array_map(fn (string $path) => fileIn($files, $path)->lines(new NoUnlockedWrites), array_keys($files));

    expect($flagged)->toBe($lines);
})->with([
    'a locked copy at the start' => ['Holiday::query()->lockForUpdate()->find($id)', [[], [], []]],
    'an unlocked copy at the start' => ['Holiday::find($id)', [[], [15], []]],
]);

it('counts a caller as locked wherever its transaction starts', function (string $body) {
    $files = [
        'app/Actions/TranslateHoliday.php' => translateHoliday(),
        'app/Actions/UpdateHoliday.php' => appFile('App\Actions', <<<PHP
            class UpdateHoliday
            {
                public function __construct(protected TranslateHoliday \$translateHoliday) {}

                public function handle(int \$id): void
                {
                    {$body};
                }

                private function translate(int \$id): void
                {
                    \$locked = Holiday::query()->lockForUpdate()->findOrFail(\$id);

                    \$this->translateHoliday->handle(\$locked);
                }
            }
            PHP),
    ];

    expect(fileIn($files, 'app/Actions/TranslateHoliday.php')->lines(new NoUnlockedWrites))->toBe([])
        ->and(fileIn($files, 'app/Actions/UpdateHoliday.php')->lines(new NoUnlockedWrites))->toBe([]);
})->with([
    'around its private method' => 'DB::transaction(fn () => $this->translate($id))',
    'inside a cache lock' => 'Cache::lock("holiday")->get(fn () => DB::transaction(fn () => $this->translate($id)))',
]);

it('judges each class of a project by the files of that project', function () {
    $check = new NoUnlockedWrites;
    $files = ['app/Actions/TranslateHoliday.php' => translateHoliday()];

    $alone = fileIn($files, 'app/Actions/TranslateHoliday.php')->lines($check);
    $called = fileIn([...$files, 'app/Actions/UpdateHoliday.php' => updateHoliday()], 'app/Actions/TranslateHoliday.php')->lines($check);

    expect($alone)->toBe([14])
        ->and($called)->toBe([]);
});

it('explains how a model handed to another class and a related record are judged', function () {
    expect((new NoUnlockedWrites)->explanation())
        ->toContain('Once a caller hands over a locked copy, each call is judged instead.')
        ->toContain('A related record follows its model\'s lock.')
        ->toContain('A value it cannot follow passes: list a file with only such callers in allowing().');
});
