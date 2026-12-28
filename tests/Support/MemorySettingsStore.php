<?php
declare(strict_types=1);

namespace Tds\CoreFrontendApi\Tests\Support;

use Tds\Frontend\Contract\SettingsStore;

/** A settings store without a database. */
final class MemorySettingsStore implements SettingsStore
{
    /** @var array<string,string> "<namespace>/<key>" => value */
    public array $values = [];

    public function get(string $namespace, string $key, ?string $default = null): ?string
    {
        return $this->values["{$namespace}/{$key}"] ?? $default;
    }

    public function getSecret(string $namespace, string $key): ?string
    {
        return null;
    }

    public function set(string $namespace, string $key, string $value, bool $secret): void
    {
        $this->values["{$namespace}/{$key}"] = $value;
    }

    public function delete(string $namespace, string $key): void
    {
        unset($this->values["{$namespace}/{$key}"]);
    }

    public function allMasked(string $namespace): array
    {
        return [];
    }
}
