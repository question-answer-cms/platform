<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Security;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Security\SessionCookie;
use QuestionAnswer\Core\Security\SessionManager;
use QuestionAnswer\Tests\Support\Auth\InMemorySessionStore;

#[CoversClass(SessionManager::class)]
#[CoversClass(SessionCookie::class)]
final class SessionManagerTest extends TestCase
{
    private int $now = 1_700_000_000;

    private InMemorySessionStore $store;

    private SessionManager $manager;

    protected function setUp(): void
    {
        $clock = fn (): int => $this->now;
        $this->store = new InMemorySessionStore($clock);
        $this->manager = new SessionManager($this->store, 1800, 43200, $clock);
    }

    public function testANewSessionIsPendingMfaByDefault(): void
    {
        $created = $this->manager->create('42');

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $created['session_id']);

        $session = $this->manager->load($created['session_id']);

        self::assertIsArray($session);
        self::assertSame(SessionManager::STATE_PENDING_MFA, $session['state']);
        self::assertSame('42', $session['user_id']);
        self::assertFalse($this->manager->isAuthenticated($session));
    }

    public function testAPendingMfaSessionReachesOnlyMfaAndLogout(): void
    {
        $session = $this->manager->load($this->manager->create('42')['session_id']);
        self::assertIsArray($session);

        self::assertTrue($this->manager->mayReach($session, 'mfa'));
        self::assertTrue($this->manager->mayReach($session, 'logout'));
        self::assertFalse($this->manager->mayReach($session, 'admin'));
        self::assertFalse($this->manager->mayReach($session, 'web'));
        self::assertFalse($this->manager->mayReach($session, 'api'));
    }

    public function testLoginRegeneratesTheSessionIdAndInvalidatesTheOldOne(): void
    {
        $oldId = $this->manager->create('42')['session_id'];

        $newId = $this->manager->login($oldId);

        self::assertIsString($newId);
        self::assertNotSame($oldId, $newId, 'a session ID that survives login is a fixation hole');
        self::assertNull($this->manager->load($oldId), 'the pre-authentication ID must be dead');
        self::assertFalse($this->store->has($oldId));
    }

    public function testAfterLoginTheSessionIsAuthenticatedAndReachesEverything(): void
    {
        $newId = $this->manager->login($this->manager->create('42')['session_id']);
        self::assertIsString($newId);

        $session = $this->manager->load($newId);
        self::assertIsArray($session);

        self::assertTrue($this->manager->isAuthenticated($session));
        self::assertTrue($this->manager->mayReach($session, 'admin'));
        self::assertTrue($this->manager->mayReach($session, 'api'));
    }

    public function testAPrivilegeChangeAlsoRegenerates(): void
    {
        $newId = $this->manager->login($this->manager->create('42')['session_id']);
        self::assertIsString($newId);

        $elevated = $this->manager->elevate($newId);

        self::assertIsString($elevated);
        self::assertNotSame($newId, $elevated);
        self::assertNull($this->manager->load($newId));
    }

    public function testElevateKeepsTheCurrentState(): void
    {
        $pendingId = $this->manager->create('42')['session_id'];

        $elevated = $this->manager->elevate($pendingId);
        self::assertIsString($elevated);

        $session = $this->manager->load($elevated);
        self::assertIsArray($session);
        self::assertSame(SessionManager::STATE_PENDING_MFA, $session['state'], 'elevating is not authenticating');
    }

    public function testAnIdleSessionExpires(): void
    {
        $id = $this->manager->create('42')['session_id'];

        $this->now += 1801;

        self::assertNull($this->manager->load($id), 'an idle session must not survive its window');
        self::assertFalse($this->store->has($id), 'the expired row is removed, not left to accumulate');
    }

    public function testTouchExtendsTheIdleWindow(): void
    {
        $id = $this->manager->create('42')['session_id'];

        $this->now += 1700;
        self::assertTrue($this->manager->touch($id));

        $this->now += 200;

        self::assertNotNull($this->manager->load($id), 'activity keeps an otherwise idle session alive');
    }

    public function testLoginDoesNotExtendTheAbsoluteDeadline(): void
    {
        // A wide idle window, so only the absolute bound can end this session.
        $clock = fn (): int => $this->now;
        $store = new InMemorySessionStore($clock);
        $manager = new SessionManager($store, 100_000, 43_200, $clock);

        $id = $manager->create('42')['session_id'];

        $this->now += 43_000;
        $newId = $manager->login($id);

        self::assertIsString($newId);

        // Past the original absolute deadline, the session dies however recently it was used.
        $this->now = 1_700_000_000 + 43_201;

        self::assertNull($manager->load($newId), 'the absolute bound exists to end a session eventually');
    }

    public function testLogoutDestroysTheSession(): void
    {
        $id = $this->manager->create('42')['session_id'];

        $this->manager->logout($id);

        self::assertNull($this->manager->load($id));
        self::assertFalse($this->store->has($id));
    }

    public function testSignOutOtherDevicesKeepsTheCurrentOne(): void
    {
        $current = $this->manager->create('42')['session_id'];
        $other = $this->manager->create('42')['session_id'];
        $unrelated = $this->manager->create('99')['session_id'];

        $revoked = $this->manager->signOutOtherDevices('42', $current);

        self::assertSame(1, $revoked);
        self::assertNotNull($this->manager->load($current));
        self::assertNull($this->manager->load($other));
        self::assertNotNull($this->manager->load($unrelated), 'another user must be untouched');
    }

    public function testAnUnknownStateFailsClosed(): void
    {
        self::assertFalse($this->manager->mayReach(['state' => 'sudo'], 'web'));
        self::assertFalse($this->manager->mayReach([], 'mfa'));
    }

    public function testLoginOnAMissingSessionReturnsNull(): void
    {
        self::assertNull($this->manager->login('does-not-exist'));
    }

    public function testTheCookieIsHostPrefixedAndHardened(): void
    {
        $cookie = new SessionCookie();
        $header = $cookie->header('abc123', 1800);

        self::assertStringStartsWith('__Host-qa_session=abc123', $header);
        self::assertStringContainsString('Path=/', $header);
        self::assertStringContainsString('Secure', $header);
        self::assertStringContainsString('HttpOnly', $header);
        self::assertStringContainsString('SameSite=Lax', $header);
        self::assertStringNotContainsString('Domain=', $header, '__Host- forbids a Domain attribute');
    }

    public function testTheCookieCanBeCleared(): void
    {
        $header = (new SessionCookie())->clear();

        self::assertStringContainsString('__Host-qa_session=;', $header);
        self::assertStringContainsString('Max-Age=0', $header);
    }

    public function testTheCookieValueIsExtracted(): void
    {
        $id = str_repeat('a', 32);

        self::assertSame(
            $id,
            (new SessionCookie())->extract('theme=dark; __Host-qa_session=' . $id . '; other=1')
        );
    }

    public function testAMalformedCookieValueIsRejected(): void
    {
        $cookie = new SessionCookie();

        self::assertNull($cookie->extract('__Host-qa_session=../../etc/passwd'));
        self::assertNull($cookie->extract('__Host-qa_session=' . str_repeat('a', 31)));
        self::assertNull($cookie->extract('__Host-qa_session='));
    }

    public function testAnAbsentCookieYieldsNull(): void
    {
        self::assertNull((new SessionCookie())->extract(null));
        self::assertNull((new SessionCookie())->extract('theme=dark'));
    }
}
