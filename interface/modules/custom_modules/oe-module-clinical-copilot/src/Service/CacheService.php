<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Service;

final class CacheService
{
    /** @var array<string, mixed> */
    private array $memory = [];

    public function get(string $key): mixed
    {
        return $this->memory[$key] ?? null;
    }

    public function set(string $key, mixed $value): void
    {
        $this->memory[$key] = $value;
    }
}
