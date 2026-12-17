<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

use QuestionAnswer\Contracts\Extension\ExtensionManifest;
use RuntimeException;

/**
 * Atomic build-directory + pointer-swap artifact recompiler (EXT-002 / ADR 0004).
 *
 * Writes compiled extension metadata into a new directory storage/compiled/<build-id>/ and
 * publishes it by atomically replacing current.php via temp file + rename(). If the optional
 * validator/compiler hook throws, current.php is never touched and the previous build continues
 * serving without interruption.
 */
final class AtomicBuildPointerRecompiler implements ArtifactRecompiler
{
    /** @var (callable(list<ExtensionManifest>): void)|null */
    private mixed $compileHook;

    private int $sequence = 0;

    /**
     * @param (callable(list<ExtensionManifest>): void)|null $compileHook
     */
    public function __construct(
        private readonly string $compiledRoot,
        ?callable $compileHook = null,
    ) {
        $this->compileHook = $compileHook;
    }

    /**
     * @param list<ExtensionManifest> $activeManifests
     */
    public function recompile(array $activeManifests): string
    {
        if ($this->compileHook !== null) {
            ($this->compileHook)($activeManifests);
        }

        if (!is_dir($this->compiledRoot) && !mkdir($this->compiledRoot, 0700, true) && !is_dir($this->compiledRoot)) {
            throw new RuntimeException('Unable to create compiled artifact directory.');
        }

        $this->sequence++;
        $buildId = sprintf('build-%04d-%s', $this->sequence, bin2hex(random_bytes(4)));
        $buildDir = $this->compiledRoot . DIRECTORY_SEPARATOR . $buildId;

        if (!mkdir($buildDir, 0700, true) && !is_dir($buildDir)) {
            throw new RuntimeException('Unable to create build directory: ' . $buildId);
        }

        $export = [];
        foreach ($activeManifests as $manifest) {
            $export[$manifest->id] = [
                'id' => $manifest->id,
                'version' => $manifest->version,
                'type' => $manifest->type,
                'entrypoint' => $manifest->entrypoint,
                'capabilities' => $manifest->capabilities,
            ];
        }

        ksort($export);

        $artifactPhp = "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export($export, true) . ";\n";
        $artifactPath = $buildDir . DIRECTORY_SEPARATOR . 'extensions.php';

        if (file_put_contents($artifactPath, $artifactPhp, LOCK_EX) === false) {
            throw new RuntimeException('Unable to write compiled extensions artifact.');
        }

        $pointerPhp = "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export($buildId, true) . ";\n";
        $tmpPointer = $this->compiledRoot . DIRECTORY_SEPARATOR . 'current.php.tmp.' . bin2hex(random_bytes(4));
        $finalPointer = $this->compiledRoot . DIRECTORY_SEPARATOR . 'current.php';

        if (file_put_contents($tmpPointer, $pointerPhp, LOCK_EX) === false) {
            throw new RuntimeException('Unable to stage build pointer file.');
        }

        if (!rename($tmpPointer, $finalPointer)) {
            if (is_file($tmpPointer)) {
                unlink($tmpPointer);
            }
            throw new RuntimeException('Unable to atomically swap build pointer file.');
        }

        return $buildId;
    }

    public function currentBuildId(): ?string
    {
        $pointer = $this->compiledRoot . DIRECTORY_SEPARATOR . 'current.php';
        if (!is_file($pointer)) {
            return null;
        }

        $value = require $pointer;

        return is_string($value) ? $value : null;
    }
}
