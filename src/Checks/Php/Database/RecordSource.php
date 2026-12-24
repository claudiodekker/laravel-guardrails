<?php

namespace ClaudioDekker\LaravelGuardrails\Checks\Php\Database;

/**
 * @internal
 */
class RecordSource
{
    /**
     * Create the source of a record.
     *
     * @param  string|null  $message  the fix when no lock protects it, or null when it is safe or cannot be followed
     * @param  string|null  $handed  the handed model it is, or is reached through
     * @param  string|null  $readFrom  the handed model it was read again from
     */
    public function __construct(
        public readonly ?string $message = null,
        public readonly ?string $handed = null,
        public readonly ?string $readFrom = null,
        public readonly bool $isLocked = false,
    ) {
        //
    }
}
