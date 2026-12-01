<?php

namespace Wardtech\Connector\Collectors;

use Wardtech\Connector\Contracts\Collector;

/**
 * The installed package list, read straight from composer.lock. We deliberately
 * ship exact names + versions and let the central server correlate them against
 * the security-advisory database — so CVE logic lives in one place you control,
 * and this client needs no composer binary at runtime.
 *
 * Each package carries `direct`: true when composer.json requires it, false when
 * it is only pulled in by another package, null when composer.json is unreadable.
 */
class ComposerCollector implements Collector
{
    public function key(): string
    {
        return 'components';
    }

    public function collect(): array
    {
        $path = base_path('composer.lock');

        if (! is_file($path)) {
            return [];
        }

        $lock = json_decode((string) file_get_contents($path), true) ?: [];
        $direct = $this->directPackages();

        return collect($lock['packages'] ?? [])
            ->map(fn (array $package) => [
                'name' => $package['name'],
                'version' => $package['version'],
                'direct' => $direct === null ? null : isset($direct[strtolower($package['name'])]),
                'active' => true,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, true>|null
     */
    protected function directPackages(): ?array
    {
        $path = base_path('composer.json');

        if (! is_file($path)) {
            return null;
        }

        $manifest = json_decode((string) file_get_contents($path), true);

        if (! is_array($manifest)) {
            return null;
        }

        $names = array_merge(
            array_keys($manifest['require'] ?? []),
            array_keys($manifest['require-dev'] ?? [])
        );

        // Composer package names are case-insensitive.
        return array_fill_keys(array_map('strtolower', $names), true);
    }
}
