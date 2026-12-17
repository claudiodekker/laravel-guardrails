<?php

use ClaudioDekker\LaravelGuardrails\Checks\Php\Database\NoUnlockedWrites;
use ClaudioDekker\LaravelGuardrails\Kind;
use ClaudioDekker\LaravelGuardrails\Testing\TestFile;

it('judges touch() like save() once the method changed the handed model', function (string $body, array $lines) {
    $file = TestFile::of(Kind::SOURCE, 'app/Actions/TouchHoliday.php', <<<PHP
        <?php

        namespace App\Actions;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;

        class TouchHoliday
        {
            public function handle(Holiday \$holiday, array \$attributes): void
            {
                {$body}
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe($lines);
})->with([
    'touch alone' => ['$holiday->touch();', []],
    'touchQuietly alone' => ['$holiday->touchQuietly();', []],
    'touch after fill in its chain' => ['$holiday->fill($attributes)->touch();', [11]],
    'touch after fill' => ['$holiday->fill($attributes); $holiday->touch();', [11]],
    'touch after a property is set' => ['$holiday->name = "Easter"; $holiday->touch();', [11]],
    'touch before a change' => ['$holiday->touch(); $holiday->name = "Easter";', []],
    'touch after a property is added to' => ['$holiday->count += 1; $holiday->touch();', [11]],
    'touch after a property is counted up' => ['$holiday->count++; $holiday->touch();', [11]],
    'touch after a property is counted up first' => ['++$holiday->count; $holiday->touch();', [11]],
    'touch after a property is counted down' => ['$holiday->count--; $holiday->touch();', [11]],
    'touch after a property is counted down first' => ['--$holiday->count; $holiday->touch();', [11]],
    'touch after an attribute is set by key' => ['$holiday["name"] = "Easter"; $holiday->touch();', [11]],
    'touchQuietly after setAttribute' => ['$holiday->setAttribute("name", "Easter"); $holiday->touchQuietly();', [11]],
]);
