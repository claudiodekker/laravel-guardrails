<?php

use ClaudioDekker\LaravelGuardrails\Checks\Php\Database\NoUnlockedWrites;
use ClaudioDekker\LaravelGuardrails\Kind;
use ClaudioDekker\LaravelGuardrails\Testing\TestFile;

it('passes a locked write in a method of the same class only when every call to it sits inside a transaction', function (string $call, array $lines) {
    $file = TestFile::of(Kind::SOURCE, 'app/Http/Controllers/HolidayController.php', <<<PHP
        <?php

        namespace App\Http\Controllers;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class HolidayController
        {
            public function update(Holiday \$holiday): void
            {
                {$call};
            }

            public function rename(Holiday \$holiday): void
            {
                DB::transaction(fn () => \$this->forward(\$holiday));
            }

            protected function forward(Holiday \$holiday): void
            {
                \$this->apply(\$holiday);
            }

            private function apply(Holiday \$holiday): void
            {
                \$locked = Holiday::query()->whereKey(\$holiday->id)->lockForUpdate()->firstOrFail();
                \$locked->update(['name' => 'Easter']);
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe($lines);
})->with([
    'a call outside a transaction' => ['$this->apply($holiday)', [28]],
    'a call inside a transaction' => ['DB::transaction(fn () => $this->apply($holiday))', []],
    'a static call outside a transaction' => ['static::apply($holiday)', [28]],
    'a call inside and a call outside a transaction' => ['DB::transaction(fn () => $this->apply($holiday)); $this->apply($holiday)', [28]],
    'a call through a helper called outside a transaction' => ['$this->forward($holiday)', [28]],
    'a call through a helper called inside a transaction' => ['DB::transaction(fn () => $this->forward($holiday))', []],
    'a call inside a transaction and a method of another class outside one' => ['DB::transaction(fn () => $this->apply($holiday)); $holiday->apply()', []],
]);

it('fails a locked write in a method of the same class that the class never calls by name', function (string $call) {
    $file = TestFile::of(Kind::SOURCE, 'app/Http/Controllers/HolidayController.php', <<<PHP
        <?php

        namespace App\Http\Controllers;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class HolidayController
        {
            public function update(Holiday \$holiday): void
            {
                {$call};
            }

            protected function apply(Holiday \$holiday): void
            {
                \$locked = Holiday::query()->whereKey(\$holiday->id)->lockForUpdate()->firstOrFail();
                \$locked->update(['name' => 'Easter']);
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([18]);
})->with([
    'no call' => ['null'],
    'a call only as a callable' => ["DB::transaction(fn () => call_user_func([\$this, 'apply'], \$holiday))"],
]);

it('passes a locked write in a method of the same class that opens its own transaction', function () {
    $file = TestFile::of(Kind::SOURCE, 'app/Http/Controllers/HolidayController.php', <<<'PHP'
        <?php

        namespace App\Http\Controllers;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class HolidayController
        {
            public function update(Holiday $holiday): void
            {
                $this->apply($holiday);
            }

            private function apply(Holiday $holiday): void
            {
                DB::transaction(function () use ($holiday) {
                    $locked = Holiday::query()->whereKey($holiday->id)->lockForUpdate()->firstOrFail();
                    $locked->update(['name' => 'Easter']);
                });
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([]);
});

it('fails a locked write in a public method outside its own transaction, though its caller holds one', function () {
    $file = TestFile::of(Kind::SOURCE, 'app/Http/Controllers/HolidayController.php', <<<'PHP'
        <?php

        namespace App\Http\Controllers;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class HolidayController
        {
            public function update(Holiday $holiday): void
            {
                DB::transaction(fn () => $this->apply($holiday));
            }

            public function apply(Holiday $holiday): void
            {
                $locked = Holiday::query()->whereKey($holiday->id)->lockForUpdate()->firstOrFail();
                $locked->update(['name' => 'Easter']);
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([18]);
});

it('flags a write in a public method of the same class once, inside it, not again at each call to it', function () {
    $file = TestFile::of(Kind::SOURCE, 'app/Http/Controllers/HolidayController.php', <<<'PHP'
        <?php

        namespace App\Http\Controllers;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class HolidayController
        {
            public function update(Holiday $holiday): void
            {
                DB::transaction(fn () => $this->rename($holiday));
                $this->rename($holiday);
                $this->forward($holiday);
            }

            public function rename(Holiday $holiday): void
            {
                $holiday->update(['name' => 'Easter']);
            }

            protected function forward(Holiday $holiday): void
            {
                $this->rename($holiday);
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([19]);
});

it('fails a write in a method of the same class on a copy it re-reads without a lock', function () {
    $file = TestFile::of(Kind::SOURCE, 'app/Http/Controllers/HolidayController.php', <<<'PHP'
        <?php

        namespace App\Http\Controllers;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class HolidayController
        {
            public function update(Holiday $holiday): void
            {
                DB::transaction(fn () => $this->apply($holiday));
            }

            private function apply(Holiday $holiday): void
            {
                $fresh = $holiday->fresh();
                $fresh->update(['name' => 'Easter']);
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe([18]);
});

it('judges the methods of each class in a file apart from those of another class', function (string $first, string $second, array $lines) {
    $file = TestFile::of(Kind::SOURCE, 'app/Http/Controllers/HolidayController.php', <<<PHP
        <?php

        namespace App\Http\Controllers;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class HolidayController
        {
            public function update(Holiday \$holiday): void
            {
                DB::transaction(fn () => \$this->apply(\$holiday));
            }

            private function apply(Holiday \$holiday): void
            {
                \$locked = Holiday::query()->whereKey(\$holiday->id)->lockForUpdate()->firstOrFail();
                \$locked->update(['name' => 'Easter']);
            }
        }

        class HolidayArchiver
        {
            public function archive(Holiday \$holiday): void
            {
                {$first};
            }

            {$second} function apply(Holiday \$holiday): void
            {
                \$locked = Holiday::query()->whereKey(\$holiday->id)->lockForUpdate()->firstOrFail();
                \$locked->update(['name' => 'Easter']);
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe($lines);
})->with([
    'a public method of the same name outside a transaction' => ['null', 'public', [32]],
    'a private method of the same name called outside a transaction' => ['$this->apply($holiday)', 'private', [32]],
]);

it('judges the methods of a class made inside a method apart from those of the class around it', function (string $call, string $visibility, array $lines) {
    $file = TestFile::of(Kind::SOURCE, 'app/Http/Controllers/HolidayController.php', <<<PHP
        <?php

        namespace App\Http\Controllers;

        use ClaudioDekker\LaravelGuardrails\Tests\Support\Models\Holiday;
        use Illuminate\Support\Facades\DB;

        class HolidayController
        {
            public function update(Holiday \$holiday): object
            {
                {$call};

                return new class
                {
                    public function archive(Holiday \$holiday): void
                    {
                        DB::transaction(fn () => \$this->apply(\$holiday));
                    }

                    {$visibility} function apply(Holiday \$holiday): void
                    {
                        \$locked = Holiday::query()->whereKey(\$holiday->id)->lockForUpdate()->firstOrFail();
                        \$locked->update(['name' => 'Easter']);
                    }
                };
            }

            protected function apply(Holiday \$holiday): void
            {
                \$locked = Holiday::query()->whereKey(\$holiday->id)->lockForUpdate()->firstOrFail();
                \$locked->update(['name' => 'Summer']);
            }
        }
        PHP);

    expect($file->lines(new NoUnlockedWrites))->toBe($lines);
})->with([
    'a helper called inside a transaction around a class whose helper of the same name is too' => ['DB::transaction(fn () => $this->apply($holiday))', 'private', []],
    'a helper never called around a class whose helper of the same name is called inside a transaction' => ['null', 'private', [32]],
]);
