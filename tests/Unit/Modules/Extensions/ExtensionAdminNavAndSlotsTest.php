<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Modules\Extensions;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Extension\ExtensionManifest;
use QuestionAnswer\Contracts\Rendering\SafeHtml;
use QuestionAnswer\Core\Rendering\ContextualEscaper;
use QuestionAnswer\Modules\Extensions\AdminNavEntry;
use QuestionAnswer\Modules\Extensions\ExtensionUiRegistry;
use QuestionAnswer\Modules\Extensions\RegistrationRejected;
use QuestionAnswer\Modules\Extensions\TemplateSlotEntry;

#[CoversClass(ExtensionUiRegistry::class)]
#[CoversClass(AdminNavEntry::class)]
#[CoversClass(TemplateSlotEntry::class)]
final class ExtensionAdminNavAndSlotsTest extends TestCase
{
    /**
     * @param list<string> $capabilities
     */
    private function manifest(string $id, array $capabilities): ExtensionManifest
    {
        return new ExtensionManifest(
            id: $id,
            name: 'Extension ' . $id,
            version: '1.0.0',
            type: 'plugin',
            coreConstraint: '^0.4',
            phpConstraint: '~8.5.0',
            license: 'Apache-2.0',
            entrypoint: 'Acme\\Ext\\Module',
            capabilities: $capabilities,
        );
    }

    public function testOrdersAdminNavAndTemplateSlotsByPriorityDescendingAndEscapesPlainStrings(): void
    {
        $registry = new ExtensionUiRegistry();
        $extA = $this->manifest('acme/alpha', [ExtensionUiRegistry::CAPABILITY_ADMIN_NAV, ExtensionUiRegistry::CAPABILITY_TEMPLATE_SLOTS]);
        $extB = $this->manifest('acme/beta', [ExtensionUiRegistry::CAPABILITY_ADMIN_NAV, ExtensionUiRegistry::CAPABILITY_TEMPLATE_SLOTS]);

        $registry->registerAdminNav($extA, new AdminNavEntry('acme/alpha', 'acme.low', 'Low Priority', '/admin/ext/low', priority: 10, requiredRole: 'editor'));
        $registry->registerAdminNav($extB, new AdminNavEntry('acme/beta', 'acme.high', 'High <script>alert(1)</script>', '/admin/ext/high', priority: 90, requiredRole: 'admin'));

        $admin = new Actor('admin-1', Actor::STATE_AUTHENTICATED, ['admin']);
        $editor = new Actor('editor-1', Actor::STATE_AUTHENTICATED, ['editor']);

        $adminNav = $registry->adminNavigationFor($admin);
        self::assertSame(['acme.high', 'acme.low'], array_map(static fn (AdminNavEntry $e): string => $e->id, $adminNav));

        $editorNav = $registry->adminNavigationFor($editor);
        self::assertSame(['acme.low'], array_map(static fn (AdminNavEntry $e): string => $e->id, $editorNav));

        // Anonymous and pending_mfa actors never see admin navigation.
        self::assertSame([], $registry->adminNavigationFor(Actor::anonymous()));
        self::assertSame([], $registry->adminNavigationFor(new Actor('admin-1', Actor::STATE_PENDING_MFA, ['admin'])));

        $escaper = new ContextualEscaper();
        $navHtml = $registry->renderAdminNavigationHtml($admin, $escaper)->toString();
        self::assertStringNotContainsString('<script>alert(1)</script>', $navHtml);
        self::assertStringContainsString('High &lt;script&gt;alert(1)&lt;/script&gt;', $navHtml);

        // Template slots: ordered by priority descending; plain strings escaped, SafeHtml preserved.
        $registry->registerSlot($extA, new TemplateSlotEntry('acme/alpha', 'question.sidebar', '<script>evil()</script>', priority: 10));
        $registry->registerSlot($extB, new TemplateSlotEntry('acme/beta', 'question.sidebar', SafeHtml::fromSanitized('<aside class="qa-ext">Trusted</aside>'), priority: 50));

        $rendered = $registry->renderSlot('question.sidebar', $escaper)->toString();
        self::assertSame(
            "<aside class=\"qa-ext\">Trusted</aside>\n&lt;script&gt;evil()&lt;/script&gt;",
            $rendered
        );
    }

    public function testRefusesUndeclaredCapabilitiesAndUnsafeAdminNavPathsFailClosed(): void
    {
        $registry = new ExtensionUiRegistry();
        $noCaps = $this->manifest('acme/nocaps', []);
        $withNav = $this->manifest('acme/nav', [ExtensionUiRegistry::CAPABILITY_ADMIN_NAV]);

        // Missing admin.nav capability refused.
        try {
            $registry->registerAdminNav($noCaps, new AdminNavEntry('acme/nocaps', 'acme.x', 'X', '/admin/ext/x'));
            self::fail('Expected missing capability refusal.');
        } catch (RegistrationRejected $e) {
            self::assertSame(RegistrationRejected::REASON_INVALID_ROUTE, $e->reasonCode);
        }

        // Missing template.slots capability refused.
        try {
            $registry->registerSlot($noCaps, new TemplateSlotEntry('acme/nocaps', 'question.sidebar', 'Hello'));
            self::fail('Expected missing slot capability refusal.');
        } catch (RegistrationRejected $e) {
            self::assertSame(RegistrationRejected::REASON_INVALID_LISTENER, $e->reasonCode);
        }

        // javascript: and non-/admin/ hrefs refused fail-closed.
        foreach (['javascript:alert(1)', 'https://evil.example/admin', '/public/page', '/admin/../etc/passwd'] as $badHref) {
            try {
                $registry->registerAdminNav($withNav, new AdminNavEntry('acme/nav', 'acme.bad', 'Bad', $badHref));
                self::fail('Expected unsafe href refusal for ' . $badHref);
            } catch (RegistrationRejected $e) {
                self::assertSame(RegistrationRejected::REASON_INVALID_ROUTE, $e->reasonCode);
            }
        }
    }
}
