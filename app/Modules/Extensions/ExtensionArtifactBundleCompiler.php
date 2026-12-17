<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

use QuestionAnswer\Contracts\Extension\ModuleInterface;
use RuntimeException;

/**
 * Compiles extension routes, services, lazy event listeners, and template namespaces/slots
 * into deterministic OPcache-friendly PHP artifacts at deploy/install time (PERF-008).
 */
final class ExtensionArtifactBundleCompiler
{
    private readonly ExtensionModuleRegistrar $registrar;

    public function __construct(?ExtensionModuleRegistrar $registrar = null)
    {
        $this->registrar = $registrar ?? new ExtensionModuleRegistrar();
    }

    /**
     * Compile all core and extension artifacts into $buildDir deterministically.
     *
     * @param list<ModuleInterface> $coreModules
     * @param list<ModuleInterface> $extensionModules
     *
     * @return array{
     *     files: array{routes: string, services: string, events: string, templates: string},
     *     totalBytes: int,
     *     checksum: string
     * }
     */
    public function compileToDirectory(
        string $buildDir,
        array $coreModules,
        array $extensionModules,
    ): array {
        if (!is_dir($buildDir) && !mkdir($buildDir, 0700, true) && !is_dir($buildDir)) {
            throw new RuntimeException('Unable to create extension artifact build directory.');
        }

        $registry = $this->registrar->compile($coreModules, $extensionModules);

        $servicesExport = [];
        foreach ($registry->services as $id => $def) {
            $servicesExport[$id] = [
                'class' => $def->class,
                'dependencies' => $def->dependencies,
                'shared' => $def->shared,
                'tags' => $def->tags,
            ];
        }
        ksort($servicesExport);

        $templateNamespaces = [];
        $templateSlots = [];
        foreach (array_merge($coreModules, $extensionModules) as $module) {
            foreach ($module->templateNamespaces() as $ns => $dir) {
                $templateNamespaces[$ns] = $dir;
            }
            foreach ($module->templateSlots() as $slot => $entries) {
                foreach ($entries as $entry) {
                    $templateSlots[$slot][] = [
                        'owner' => $module->id(),
                        'template' => $entry['template'],
                        'priority' => $entry['priority'],
                    ];
                }
            }
        }
        ksort($templateNamespaces);
        foreach ($templateSlots as &$slotEntries) {
            usort($slotEntries, static fn (array $a, array $b): int => $b['priority'] <=> $a['priority']);
        }
        unset($slotEntries);
        ksort($templateSlots);

        $payloads = [
            'routes' => $this->renderPhpReturn($registry->routes),
            'services' => $this->renderPhpReturn(['definitions' => $servicesExport, 'aliases' => $registry->aliases]),
            'events' => $this->renderPhpReturn($registry->listeners),
            'templates' => $this->renderPhpReturn(['namespaces' => $templateNamespaces, 'slots' => $templateSlots]),
        ];

        $files = [];
        $totalBytes = 0;
        $hashCtx = hash_init('sha256');

        foreach ($payloads as $name => $php) {
            $path = $buildDir . DIRECTORY_SEPARATOR . $name . '.php';
            if (file_put_contents($path, $php, LOCK_EX) === false) {
                throw new RuntimeException('Unable to write compiled artifact: ' . $name);
            }
            $files[$name] = $path;
            $totalBytes += strlen($php);
            hash_update($hashCtx, $name . "\0" . $php);
        }

        return [
            'files' => [
                'routes' => $files['routes'],
                'services' => $files['services'],
                'events' => $files['events'],
                'templates' => $files['templates'],
            ],
            'totalBytes' => $totalBytes,
            'checksum' => hash_final($hashCtx),
        ];
    }

    /**
     * @param array<mixed> $data
     */
    private function renderPhpReturn(array $data): string
    {
        return "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export($data, true) . ";\n";
    }
}
