<?php

use ClaudioDekker\LaravelGuardrails\Checks\Php\Database\NoUnlockedWrites;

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
        'app/Http/Controllers/Controller.php' => appFile('App\Http\Controllers', <<<'PHP'
            abstract class Controller
            {
                protected TranslateHoliday $typed;

                public function __construct(protected TranslateHoliday $promoted) {}
            }
            PHP),
        'app/Http/Controllers/HolidayController.php' => appFile('App\Http\Controllers', <<<PHP
            class HolidayController extends Controller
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
    'a typed property of its parent' => ['', '$this->typed->handle($holiday)', [16]],
    'a promoted property of its parent' => ['', '$this->promoted->handle($holiday)', [16]],
    'a property typed as the class or null' => ['protected TranslateHoliday|null $translate;', '$this->translate->handle($holiday)', [16]],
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
    'a property typed as one of two classes' => ['protected TranslateHoliday|\App\Actions\RenameHoliday $translate;', '$this->translate->handle($holiday)', []],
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

it('judges the model a class hands to the method it overrides', function () {
    $files = [
        'app/Actions/TranslateHoliday.php' => translateHoliday(),
        'app/Actions/UpdateHoliday.php' => updateHoliday(),
        'app/Actions/RenameHoliday.php' => appFile('App\Actions', <<<'PHP'
            class RenameHoliday extends TranslateHoliday
            {
                public function handle(Holiday $holiday, array $texts = []): void
                {
                    parent::handle($holiday, $texts);
                }
            }
            PHP),
    ];

    expect(fileIn($files, 'app/Actions/RenameHoliday.php')->lines(new NoUnlockedWrites))->toBe([14]);
});
