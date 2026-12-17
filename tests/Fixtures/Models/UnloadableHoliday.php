<?php

namespace ClaudioDekker\LaravelGuardrails\Tests\Fixtures\Models;

use ClaudioDekker\LaravelGuardrails\Tests\Fixtures\Models\Concerns\HasMissingTrait;
use Illuminate\Database\Eloquent\Model;

class UnloadableHoliday extends Model
{
    use HasMissingTrait;
}
