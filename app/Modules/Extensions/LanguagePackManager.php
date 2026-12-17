<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

use QuestionAnswer\Contracts\Auth\Actor;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Manages data-only language packs through ExtensionLifecycleService (I18N-010 / ADR 0001 D8).
 *
 * - Installs, activates, deactivates, and uninstalls language packs through the standard
 *   admin+step-up extension lifecycle with zero PHP entrypoints.
 * - Resolves overlapping message keys strictly by declared pack precedence (never load order)
 *   and reports every conflict.
 * - Uninstall removes every key owned by the pack, leaving zero orphan keys.
 */
final class LanguagePackManager
{
    /** @var array<string, LanguagePackDescriptor> */
    private array $packs = [];

    public function __construct(
        private readonly ExtensionLifecycleService $lifecycle,
        private readonly ExtensionStateStore $store,
    ) {
    }

    /**
     * Assert that an extracted language pack directory contains no executable PHP files.
     *
     * @throws ManifestRejected
     */
    public function assertNoExecutablePhpFiles(string $packDirectory): void
    {
        if (!is_dir($packDirectory)) {
            throw ManifestRejected::because(
                ManifestRejected::REASON_INVALID_DIRECTORY,
                sprintf('language pack directory "%s" does not exist', $packDirectory)
            );
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($packDirectory, RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo || !$file->isFile()) {
                continue;
            }

            $ext = strtolower($file->getExtension());
            if (in_array($ext, ['php', 'phtml', 'phar', 'php5', 'php8'], true)) {
                throw ManifestRejected::because(
                    ManifestRejected::REASON_LANGUAGE_PACK_ENTRYPOINT,
                    sprintf('language pack must be data-only; forbidden PHP file "%s"', $file->getFilename())
                );
            }
        }
    }

    /**
     * Install and activate a validated data-only language pack through the extension lifecycle.
     *
     * @throws LifecycleRejected
     */
    public function installAndActivate(Actor $actor, LanguagePackDescriptor $pack, int $now): ExtensionRecord
    {
        $this->lifecycle->install($actor, $pack->manifest, $now);
        $active = $this->lifecycle->activate($actor, $pack->manifest->id, $now);
        $this->packs[$pack->manifest->id] = $pack;

        return $active;
    }

    /**
     * Deactivate (if active) and uninstall a language pack, removing all of its keys with zero orphans.
     *
     * @throws LifecycleRejected
     */
    public function uninstall(Actor $actor, string $packId, int $now): void
    {
        $record = $this->store->find($packId);
        if ($record !== null && $record->isActive()) {
            $this->lifecycle->deactivate($actor, $packId, $now);
        }

        $this->lifecycle->uninstall($actor, $packId, $now);
        unset($this->packs[$packId]);
    }

    /**
     * Resolve merged messages and reported conflicts for ($locale, $domain) across active packs.
     *
     * Resolution is strictly ordered by declared precedence (higher precedence wins regardless of
     * installation or load order; ties break deterministically by pack ID ascending).
     *
     * @return array{messages: array<string, string>, conflicts: list<LanguagePackConflict>}
     */
    public function resolveCatalogue(string $locale, string $domain): array
    {
        $matching = [];
        foreach ($this->packs as $packId => $pack) {
            $record = $this->store->find($packId);
            if ($record === null || !$record->isActive()) {
                continue;
            }

            if (strcasecmp($pack->locale, $locale) !== 0) {
                continue;
            }

            if (!isset($pack->catalogues[$domain])) {
                continue;
            }

            $matching[] = $pack;
        }

        // Sort ascending by declared precedence (and pack ID) so later entries override earlier ones deterministically.
        usort(
            $matching,
            static fn (LanguagePackDescriptor $a, LanguagePackDescriptor $b): int =>
                ($a->precedence <=> $b->precedence) ?: strcmp($a->manifest->id, $b->manifest->id)
        );

        $messages = [];
        /** @var array<string, array{packId: string, precedence: int}> $owners */
        $owners = [];
        $conflicts = [];

        foreach ($matching as $pack) {
            foreach ($pack->catalogues[$domain] as $key => $pattern) {
                if (isset($owners[$key])) {
                    $conflicts[] = new LanguagePackConflict(
                        locale: $pack->locale,
                        domain: $domain,
                        key: $key,
                        winningPackId: $pack->manifest->id,
                        winningPrecedence: $pack->precedence,
                        overriddenPackId: $owners[$key]['packId'],
                        overriddenPrecedence: $owners[$key]['precedence'],
                    );
                }

                $messages[$key] = $pattern;
                $owners[$key] = [
                    'packId' => $pack->manifest->id,
                    'precedence' => $pack->precedence,
                ];
            }
        }

        ksort($messages);

        return [
            'messages' => $messages,
            'conflicts' => $conflicts,
        ];
    }
}
