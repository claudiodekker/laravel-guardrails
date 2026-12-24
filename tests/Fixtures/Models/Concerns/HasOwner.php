<?php

namespace ClaudioDekker\LaravelGuardrails\Tests\Fixtures\Models\Concerns;

use ClaudioDekker\LaravelGuardrails\Tests\Fixtures\Models\HolidayOwner;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait HasOwner
{
    /**
     * Get the owner.
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(HolidayOwner::class);
    }
}
