<?php

namespace ClaudioDekker\LaravelGuardrails\Tests\Fixtures\Models;

use ClaudioDekker\LaravelGuardrails\Tests\Fixtures\Models\Concerns\HasOwner;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Holiday extends Model
{
    use HasOwner;

    /**
     * Get the casts of the attributes.
     */
    protected function casts(): array
    {
        return ['season' => Season::class];
    }

    /**
     * Get the translations.
     */
    public function translations(): HasMany
    {
        return $this->hasMany(HolidayTranslation::class);
    }

    /**
     * Get the items.
     */
    public function items()
    {
        return $this->hasMany(HolidayItem::class);
    }

    /**
     * Get the translation in the given language.
     */
    public function translation(string $locale): ?HolidayTranslation
    {
        return $this->translations->firstWhere('locale', $locale);
    }

    /**
     * Get the English translation, or another one.
     */
    public function firstTranslation(): HolidayTranslation
    {
        return $this->translation('en') ?? $this->otherTranslation();
    }

    /**
     * Get another translation.
     */
    public function otherTranslation(): HolidayTranslation
    {
        return $this->firstTranslation();
    }

    /**
     * Make a translation without saving it.
     */
    public function newTranslation(string $locale): HolidayTranslation
    {
        return $this->translations()->make(['locale' => $locale]);
    }

    /**
     * Make an item for the owner without saving it.
     */
    public function newItem(): HolidayItem
    {
        $owner = rescue(function () {
            return $this->owner;
        });

        return $this->items()->make(['owner_id' => $owner?->getKey()]);
    }

    /**
     * Make the next item for the owner without saving it.
     */
    public function nextItem(): HolidayItem
    {
        return $this->items()->make([
            'owner_id' => rescue(function () {
                return $this->owner;
            })?->getKey(),
        ]);
    }

    /**
     * Get a copy to change, naming its owner through a callback.
     */
    public function draft(): self
    {
        return tap($this->replicate(), function () {
            return $this->owner;
        });
    }

    /**
     * Get a translation under a lock.
     */
    public function lockedTranslation(): HolidayTranslation
    {
        return $this->translations()->lockForUpdate()->firstOrFail();
    }

    /**
     * Get the label.
     */
    protected function label(): Attribute
    {
        return Attribute::get(fn () => $this->owner->name);
    }

    /**
     * Get the season.
     */
    public function season()
    {
        return $this->attributes['season'];
    }
}
