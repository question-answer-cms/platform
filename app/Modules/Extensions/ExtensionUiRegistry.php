<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Extension\ExtensionManifest;
use QuestionAnswer\Contracts\Rendering\Escaper;
use QuestionAnswer\Contracts\Rendering\SafeHtml;

/**
 * Build-time and render-time registry for extension admin navigation and template slots (EXT-004).
 *
 * Enforces:
 * - Manifest capability declarations ('admin.nav' / 'template.slots') are required before registration.
 * - Admin nav links must be root-relative paths under /admin/ without traversal.
 * - Entries order deterministically by priority descending (higher priority renders first).
 * - Plain-string slot content is always escaped via Escaper::html(); only typed SafeHtml passes through.
 */
final class ExtensionUiRegistry
{
    public const CAPABILITY_ADMIN_NAV = 'admin.nav';
    public const CAPABILITY_TEMPLATE_SLOTS = 'template.slots';

    private const SLOT_PATTERN = '/^[a-z0-9]+(?:\.[a-z0-9_-]+)*$/';
    private const NAV_ID_PATTERN = '/^[a-z0-9]+(?:\.[a-z0-9_-]+)*$/';
    private const CONTROL_OR_BIDI_PATTERN = '/[\x00-\x1F\x7F\x{200E}\x{200F}\x{061C}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    /** @var array<string, array{entry: AdminNavEntry, seq: int}> */
    private array $adminNav = [];

    /** @var array<string, list<array{entry: TemplateSlotEntry, seq: int}>> */
    private array $slots = [];

    private int $sequence = 0;

    /**
     * Register an admin navigation entry declared by an extension.
     *
     * @throws RegistrationRejected
     */
    public function registerAdminNav(ExtensionManifest $manifest, AdminNavEntry $entry): void
    {
        if (!in_array(self::CAPABILITY_ADMIN_NAV, $manifest->capabilities, true)) {
            throw RegistrationRejected::because(
                RegistrationRejected::REASON_INVALID_ROUTE,
                sprintf('extension "%s" must declare capability "%s" to add admin navigation', $manifest->id, self::CAPABILITY_ADMIN_NAV)
            );
        }

        if ($entry->extensionId !== $manifest->id) {
            throw RegistrationRejected::because(
                RegistrationRejected::REASON_INVALID_ROUTE,
                sprintf('admin nav entry owner "%s" does not match manifest "%s"', $entry->extensionId, $manifest->id)
            );
        }

        if (preg_match(self::NAV_ID_PATTERN, $entry->id) !== 1) {
            throw RegistrationRejected::because(
                RegistrationRejected::REASON_INVALID_ROUTE,
                sprintf('invalid admin nav id "%s"', $entry->id)
            );
        }

        if (isset($this->adminNav[$entry->id])) {
            throw RegistrationRejected::because(
                RegistrationRejected::REASON_DUPLICATE_EXTENSION_ROUTE,
                sprintf('duplicate admin nav id "%s"', $entry->id)
            );
        }

        $label = trim($entry->label);
        if ($label === '' || preg_match(self::CONTROL_OR_BIDI_PATTERN, $label) === 1) {
            throw RegistrationRejected::because(
                RegistrationRejected::REASON_INVALID_ROUTE,
                'admin nav label must be non-empty and free of control or bidi characters'
            );
        }

        if (
            !str_starts_with($entry->href, '/admin/')
            || str_contains($entry->href, '..')
            || preg_match(self::CONTROL_OR_BIDI_PATTERN, $entry->href) === 1
        ) {
            throw RegistrationRejected::because(
                RegistrationRejected::REASON_INVALID_ROUTE,
                sprintf('admin nav href "%s" must be a safe root-relative /admin/ path', $entry->href)
            );
        }

        $this->adminNav[$entry->id] = [
            'entry' => $entry,
            'seq' => $this->sequence++,
        ];
    }

    /**
     * Register a template slot entry declared by an extension.
     *
     * @throws RegistrationRejected
     */
    public function registerSlot(ExtensionManifest $manifest, TemplateSlotEntry $entry): void
    {
        if (!in_array(self::CAPABILITY_TEMPLATE_SLOTS, $manifest->capabilities, true)) {
            throw RegistrationRejected::because(
                RegistrationRejected::REASON_INVALID_LISTENER,
                sprintf('extension "%s" must declare capability "%s" to populate template slots', $manifest->id, self::CAPABILITY_TEMPLATE_SLOTS)
            );
        }

        if ($entry->extensionId !== $manifest->id) {
            throw RegistrationRejected::because(
                RegistrationRejected::REASON_INVALID_LISTENER,
                sprintf('slot entry owner "%s" does not match manifest "%s"', $entry->extensionId, $manifest->id)
            );
        }

        if (preg_match(self::SLOT_PATTERN, $entry->slot) !== 1) {
            throw RegistrationRejected::because(
                RegistrationRejected::REASON_INVALID_LISTENER,
                sprintf('invalid template slot name "%s"', $entry->slot)
            );
        }

        $this->slots[$entry->slot][] = [
            'entry' => $entry,
            'seq' => $this->sequence++,
        ];
    }

    /**
     * Return visible admin navigation entries for $actor, ordered by priority descending.
     *
     * @return list<AdminNavEntry>
     */
    public function adminNavigationFor(Actor $actor): array
    {
        if (!$actor->isAuthenticated()) {
            return [];
        }

        $visible = [];
        foreach ($this->adminNav as $item) {
            $requiredRole = $item['entry']->requiredRole;
            if ($actor->hasRole('admin') || $actor->hasRole($requiredRole)) {
                $visible[] = $item;
            }
        }

        usort(
            $visible,
            static fn (array $a, array $b): int => ($b['entry']->priority <=> $a['entry']->priority)
                ?: ($a['seq'] <=> $b['seq'])
        );

        return array_map(static fn (array $item): AdminNavEntry => $item['entry'], $visible);
    }

    /**
     * Render visible admin navigation list items safely through $escaper.
     */
    public function renderAdminNavigationHtml(Actor $actor, Escaper $escaper): SafeHtml
    {
        $entries = $this->adminNavigationFor($actor);
        $parts = [];

        foreach ($entries as $entry) {
            $parts[] = sprintf(
                '<li><a class="qa-nav-link" href="%s">%s</a></li>',
                $escaper->url($entry->href),
                $escaper->html($entry->label)
            );
        }

        return SafeHtml::fromSanitized(implode("\n", $parts));
    }

    /**
     * Return slot entries for $slot ordered by priority descending.
     *
     * @return list<TemplateSlotEntry>
     */
    public function slotEntries(string $slot): array
    {
        $items = $this->slots[$slot] ?? [];

        usort(
            $items,
            static fn (array $a, array $b): int => ($b['entry']->priority <=> $a['entry']->priority)
                ?: ($a['seq'] <=> $b['seq'])
        );

        return array_map(static fn (array $item): TemplateSlotEntry => $item['entry'], $items);
    }

    /**
     * Render all contributions for $slot in priority order, escaping plain strings and
     * passing through typed SafeHtml values (SEC-C-02).
     */
    public function renderSlot(string $slot, Escaper $escaper): SafeHtml
    {
        $chunks = [];

        foreach ($this->slotEntries($slot) as $entry) {
            $chunks[] = $entry->content instanceof SafeHtml
                ? $entry->content->toString()
                : $escaper->html($entry->content);
        }

        return SafeHtml::fromSanitized(implode("\n", $chunks));
    }
}
