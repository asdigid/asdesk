<?php

namespace App;

use InvalidArgumentException;

final readonly class PanelModule
{
    /**
     * @param  list<string>  $features
     */
    public function __construct(
        public string $key,
        public string $name,
        public bool $commercial,
        public array $features = [],
    ) {
        if (! preg_match('/\A[a-z][a-z0-9-]{1,63}\z/', $key)) {
            throw new InvalidArgumentException('Panel module keys must be lowercase identifiers.');
        }

        if (trim($name) === '') {
            throw new InvalidArgumentException('Panel module names cannot be empty.');
        }

        foreach ($features as $feature) {
            if (! is_string($feature) || ! preg_match('/\A[a-z][a-z0-9_.-]{1,95}\z/', $feature)) {
                throw new InvalidArgumentException('Panel module features must be lowercase identifiers.');
            }
        }
    }
}
