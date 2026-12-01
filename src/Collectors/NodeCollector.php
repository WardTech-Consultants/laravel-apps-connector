<?php

namespace Wardtech\Connector\Collectors;

use Wardtech\Connector\Contracts\Collector;

/**
 * The installed npm package list, read straight from package-lock.json. Like
 * ComposerCollector we ship exact names + versions and let the central server
 * correlate them against the advisory database — so this client needs no node
 * or npm binary at runtime. Handles lockfile v2/v3 (the `packages` map) as well
 * as the legacy v1 (`dependencies`) shape.
 *
 * Each package carries `direct`: true when package.json lists it, false when it
 * is only pulled in by another package, null when the root manifest is unreadable.
 */
class NodeCollector implements Collector
{
    protected const DEPENDENCY_KEYS = [
        'dependencies',
        'devDependencies',
        'optionalDependencies',
        'peerDependencies',
    ];

    public function key(): string
    {
        return 'node_components';
    }

    public function collect(): array
    {
        $path = base_path('package-lock.json');

        if (! is_file($path)) {
            return [];
        }

        $lock = json_decode((string) file_get_contents($path), true) ?: [];

        // lockfile v2/v3: authoritative `packages` map keyed by install path.
        if (! empty($lock['packages'])) {
            $direct = $this->directPackages($lock['packages'][''] ?? null);

            return collect($lock['packages'])
                ->reject(fn ($meta, $path) => $path === '' || strpos($path, 'node_modules/') === false)
                ->map(function (array $meta, string $path) use ($direct) {
                    $name = substr($path, strrpos($path, 'node_modules/') + strlen('node_modules/'));

                    return [
                        'name' => $name,
                        'version' => $meta['version'] ?? null,
                        'dev' => (bool) ($meta['dev'] ?? false),
                        // A copy nested under another package is never the one package.json resolves to.
                        'direct' => $direct === null ? null : ($path === 'node_modules/'.$name && isset($direct[$name])),
                        'active' => true,
                    ];
                })
                ->filter(fn (array $pkg) => $pkg['version'] !== null)
                ->values()
                ->all();
        }

        $direct = $this->directPackages(null);

        // legacy lockfile v1: flat `dependencies` map keyed by package name.
        return collect($lock['dependencies'] ?? [])
            ->map(fn (array $meta, string $name) => [
                'name' => $name,
                'version' => $meta['version'] ?? null,
                'dev' => (bool) ($meta['dev'] ?? false),
                'direct' => $direct === null ? null : isset($direct[$name]),
                'active' => true,
            ])
            ->filter(fn (array $pkg) => $pkg['version'] !== null)
            ->values()
            ->all();
    }

    /**
     * Names declared by the project itself: from the lockfile's root entry when it
     * has one (v2/v3), otherwise from package.json.
     *
     * @return array<string, true>|null
     */
    protected function directPackages(?array $root): ?array
    {
        if ($root === null) {
            $path = base_path('package.json');
            $root = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        }

        if (! is_array($root)) {
            return null;
        }

        $names = [];

        foreach (self::DEPENDENCY_KEYS as $key) {
            $names = array_merge($names, array_keys($root[$key] ?? []));
        }

        return array_fill_keys($names, true);
    }
}
