<?php

use ClaudioDekker\LaravelGuardrails\Checks\Php\Database\NoUnlockedWrites;
use ClaudioDekker\LaravelGuardrails\Kind;
use ClaudioDekker\LaravelGuardrails\Testing\TestFile;
use Composer\Autoload\ClassLoader;

it('judges a parameter whose model would fail to load, since it loads no class', function () {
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

    expect($file->lines(new NoUnlockedWrites))->toBe([12, 13]);
});

it('fails a write on a model that extends another model of the app', function () {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/DeleteHoliday.php', <<<'PHP'
        <?php

        namespace App\Actions;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\PublicHoliday;

        class DeleteHoliday
        {
            public function handle(PublicHoliday $holiday): void
            {
                $holiday->delete();
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([11]);
});

it('fails a write on a model whose parent is named in another case, as PHP reads class names', function () {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/DeleteHoliday.php', <<<'PHP'
        <?php

        namespace App\Actions;

        use ClaudioDekker\LaravelGuardrails\Tests\Fixtures\Models\LowercasedHoliday;

        class DeleteHoliday
        {
            public function handle(LowercasedHoliday $holiday): void
            {
                $holiday->delete();
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([11]);
});

it('fails a write on a model whose class is declared in another case than its type names it', function () {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/DeleteHoliday.php', <<<'PHP'
        <?php

        namespace App\Actions;

        use ClaudioDekker\LaravelGuardrails\Tests\Fixtures\Models\CasedHoliday;

        class DeleteHoliday
        {
            public function handle(CasedHoliday $holiday): void
            {
                $holiday->delete();
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([11]);
});

it('looks up whether a class is a model in the project being judged before the file Composer loads', function () {
    $check = new NoUnlockedWrites;

    $lines = fn (array $models) => fileIn(['app/Actions/EditHoliday.php' => appFile('App\Actions', <<<'PHP'
        class EditHoliday
        {
            public function handle(Holiday $holiday, \App\Models\Retreat $retreat): void
            {
                $holiday->save();
                $retreat->save();
            }
        }
        PHP), ...$models], 'app/Actions/EditHoliday.php')->lines($check);

    $loaded = $lines([]);
    $judged = $lines([
        'app/Models/Holiday.php' => '<?php namespace ClaudioDekker\LaravelGuardrails\Tests\Fixtures\Models; class Holiday {}',
        'app/Models/Record.php' => '<?php namespace App\Models; abstract class Record extends \Illuminate\Database\Eloquent\Model {}',
        'app/Models/Retreat.php' => '<?php namespace App\Models; class Retreat extends Record {}',
    ]);

    expect($loaded)->toBe([14])
        ->and($judged)->toBe([15]);
});

it('passes a write on a parameter whose class extends no model it can find', function (string $type) {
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

    expect($file->lines(new NoUnlockedWrites))->toBe([]);
})->with([
    'a parent that does not exist' => '\ClaudioDekker\LaravelGuardrails\Tests\Fixtures\Models\OrphanedHoliday',
    'a class that extends itself' => '\ClaudioDekker\LaravelGuardrails\Tests\Fixtures\Models\LoopedHoliday',
]);

it('passes a write on a parameter whose class file declares no model by that name', function (string $contents) {
    $path = tempnam(sys_get_temp_dir(), 'guardrails');
    file_put_contents($path, $contents);

    $loader = new ClassLoader(sys_get_temp_dir().'/guardrails-vendor');
    $loader->addClassMap(['App\Models\BrokenHoliday' => $path]);
    $loader->register();

    $file = TestFile::of(Kind::SOURCE, 'app/Actions/DeleteHoliday.php', <<<'PHP'
        <?php

        namespace App\Actions;

        use App\Models\BrokenHoliday;

        class DeleteHoliday
        {
            public function handle(BrokenHoliday $holiday): void
            {
                $holiday->delete();
            }
        }
        PHP);

    try {
        expect($file->lines(new NoUnlockedWrites))->toBe([]);
    } finally {
        $loader->unregister();
        unlink($path);
    }
})->with([
    'a file that does not parse' => '<?php namespace App\Models; class BrokenHoliday extends',
    'a file where another class is the model' => '<?php namespace App\Models; class Holiday extends \Illuminate\Database\Eloquent\Model {} class BrokenHoliday {}',
]);

it('passes a write on a parameter whose class file the autoloader names but is gone, without a warning', function () {
    $loader = new ClassLoader(sys_get_temp_dir().'/guardrails-vendor');
    $loader->addClassMap(['App\Models\BrokenHoliday' => sys_get_temp_dir().'/guardrails-gone/BrokenHoliday.php']);
    $loader->register();

    $file = TestFile::of(Kind::SOURCE, 'app/Actions/DeleteHoliday.php', <<<'PHP'
        <?php

        namespace App\Actions;

        use App\Models\BrokenHoliday;

        class DeleteHoliday
        {
            public function handle(BrokenHoliday $holiday): void
            {
                $holiday->delete();
            }
        }
        PHP);

    set_error_handler(fn (int $severity, string $message) => throw new ErrorException($message, 0, $severity));

    try {
        expect($file->lines(new NoUnlockedWrites))->toBe([]);
    } finally {
        restore_error_handler();
        $loader->unregister();
    }
});
