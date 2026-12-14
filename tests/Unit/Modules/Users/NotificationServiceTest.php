<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Modules\Users;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Core\Security\AuthorizationDenied;
use QuestionAnswer\Modules\Users\BookmarkService;
use QuestionAnswer\Modules\Users\NotificationRejected;
use QuestionAnswer\Modules\Users\NotificationService;
use QuestionAnswer\Modules\Users\NotificationType;
use QuestionAnswer\Modules\Users\UnsubscribeToken;
use QuestionAnswer\Tests\Support\Content\RecordingAuthorizer;
use QuestionAnswer\Tests\Support\Mail\RecordingMailer;
use QuestionAnswer\Tests\Support\Users\InMemoryNotificationStore;
use QuestionAnswer\Tests\Support\Users\InMemoryRecipientDirectory;

#[CoversClass(NotificationService::class)]
#[CoversClass(BookmarkService::class)]
#[CoversClass(UnsubscribeToken::class)]
#[CoversClass(NotificationType::class)]
#[CoversClass(NotificationRejected::class)]
final class NotificationServiceTest extends TestCase
{
    private const BASE = 'https://example.com';

    private InMemoryNotificationStore $store;

    private InMemoryRecipientDirectory $directory;

    private RecordingMailer $mailer;

    private UnsubscribeToken $tokens;

    protected function setUp(): void
    {
        $this->store = new InMemoryNotificationStore();
        $this->store->visible = ['q1' => true, 'q2' => false];
        $this->directory = new InMemoryRecipientDirectory();
        $this->directory->add('7', 'voter@example.com', 'de');
        $this->directory->add('8', 'other@example.com');
        $this->mailer = new RecordingMailer();
        $this->tokens = new UnsubscribeToken('test-secret');
    }

    private function service(): NotificationService
    {
        return new NotificationService($this->store, $this->directory, $this->mailer, $this->tokens, self::BASE);
    }

    /**
     * @param list<string> $allowed
     */
    private function bookmarks(array $allowed = ['bookmark.create', 'bookmark.delete']): BookmarkService
    {
        return new BookmarkService($this->store, new RecordingAuthorizer($allowed));
    }

    private function actor(string $userId = '7'): Actor
    {
        return new Actor(userId: $userId, state: Actor::STATE_AUTHENTICATED, roles: ['member']);
    }

    public function testAQuestionCanBeBookmarkedAndUnbookmarked(): void
    {
        $service = $this->bookmarks();

        $service->bookmark($this->actor(), 'q1');
        self::assertSame(['q1'], $service->bookmarks('7'));

        $service->unbookmark($this->actor(), 'q1');
        self::assertSame([], $service->bookmarks('7'));
    }

    public function testHiddenContentCannotBeBookmarked(): void
    {
        $this->expectException(NotificationRejected::class);

        $this->bookmarks()->bookmark($this->actor(), 'q2');
    }

    public function testBookmarksRespectVisibilityWhenListed(): void
    {
        $this->store->visible['q1'] = false;

        self::assertSame([], $this->bookmarks()->bookmarks('7'));
    }

    public function testBookmarkingIsAuthorised(): void
    {
        $this->expectException(AuthorizationDenied::class);

        $this->bookmarks(allowed: [])->bookmark($this->actor(), 'q1');
    }

    public function testAnAnswerNotifiesBookmarkers(): void
    {
        $this->store->bookmark('7', 'q1');
        $this->store->bookmark('8', 'q1');

        $created = $this->service()->notifyAnswer('42', 'q1');

        self::assertSame(2, $created);
        self::assertCount(2, $this->store->all());
        self::assertCount(2, $this->mailer->queued);
    }

    public function testTheActorIsNotNotifiedOfTheirOwnAction(): void
    {
        $this->store->bookmark('7', 'q1');

        self::assertSame(0, $this->service()->notifyAnswer('7', 'q1'));
    }

    public function testHiddenContentProducesNoNotification(): void
    {
        $this->store->bookmark('7', 'q2');

        self::assertSame(0, $this->service()->notifyAnswer('42', 'q2'));
    }

    public function testAnOptedOutTypeIsNotCreatedAtAll(): void
    {
        $this->store->bookmark('7', 'q1');
        $service = $this->service();
        $service->setPreference($this->actor('7'), NotificationType::ANSWER, false);

        self::assertSame(0, $service->notifyAnswer('42', 'q1'));
        self::assertSame([], $this->store->all());
        self::assertSame([], $this->mailer->queued, 'opting out stops both the row and the email');
    }

    public function testTheEmailCarriesOneClickUnsubscribeHeaders(): void
    {
        $this->store->bookmark('7', 'q1');

        $this->service()->notifyAnswer('42', 'q1');

        $headers = $this->mailer->queued[0]->headers;

        self::assertArrayHasKey('List-Unsubscribe', $headers);
        self::assertStringStartsWith('<https://example.com/notifications/unsubscribe?token=', $headers['List-Unsubscribe']);
        self::assertSame('List-Unsubscribe=One-Click', $headers['List-Unsubscribe-Post']);
        self::assertSame('auto-generated', $headers['Auto-Submitted']);
        self::assertStringContainsString('/notifications/unsubscribe?token=', $this->mailer->queued[0]->textBody);
        self::assertSame('de', $this->mailer->queued[0]->locale);
    }

    public function testTheUnsubscribeLinkDisablesOnlyItsType(): void
    {
        $token = $this->tokens->for('7', NotificationType::ANSWER);

        $service = $this->service();
        self::assertSame(NotificationType::ANSWER, $service->unsubscribe($token));

        self::assertFalse($service->isEnabled('7', NotificationType::ANSWER));
        self::assertTrue($service->isEnabled('7', NotificationType::ACCEPTED));
    }

    public function testATamperedUnsubscribeTokenIsRefused(): void
    {
        $token = $this->tokens->for('7', NotificationType::ANSWER);
        $token[0] = $token[0] === 'A' ? 'B' : 'A';

        $service = $this->service();

        self::assertNull($service->unsubscribe($token));
        self::assertTrue($service->isEnabled('7', NotificationType::ANSWER));
    }

    public function testAnAcceptedAnswerNotifiesItsAuthorOnce(): void
    {
        $created = $this->service()->notifyAccepted('42', 'q1', '7');

        self::assertSame(1, $created);
        self::assertSame(NotificationType::ACCEPTED, $this->store->all()[0]['type']);
    }

    public function testAcceptingYourOwnAnswerDoesNotNotify(): void
    {
        self::assertSame(0, $this->service()->notifyAccepted('7', 'q1', '7'));
    }

    public function testAMentionOnHiddenContentIsNotCreated(): void
    {
        self::assertSame(0, $this->service()->notifyMention('42', 'q2', '7'));
    }

    public function testAMentionIsCreatedForVisibleContent(): void
    {
        self::assertSame(1, $this->service()->notifyMention('42', 'q1', '7'));
    }

    public function testTheInboxExcludesContentThatIsNoLongerVisible(): void
    {
        $this->store->bookmark('7', 'q1');
        $this->service()->notifyAnswer('42', 'q1');

        self::assertCount(1, $this->service()->inbox('7'));

        $this->store->visible['q1'] = false;

        self::assertCount(0, $this->service()->inbox('7'), 'a hidden node drops out of the inbox');
    }

    public function testANotificationCanBeMarkedRead(): void
    {
        $this->store->bookmark('7', 'q1');
        $this->service()->notifyAnswer('42', 'q1');

        $id = $this->service()->inbox('7')[0]['id'];

        $this->service()->markRead($this->actor('7'), $id);

        self::assertNotNull($this->service()->inbox('7')[0]['readAt']);
    }

    public function testAnUnknownPreferenceTypeIsRefused(): void
    {
        $this->expectException(NotificationRejected::class);

        $this->service()->setPreference($this->actor('7'), 'weekly-digest', false);
    }
}
