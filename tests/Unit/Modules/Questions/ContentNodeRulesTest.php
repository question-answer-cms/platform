<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Modules\Questions;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Modules\Questions\ContentNode;
use QuestionAnswer\Modules\Questions\ContentNodeRejected;
use QuestionAnswer\Modules\Questions\ContentNodeRules;
use QuestionAnswer\Modules\Questions\ContentNodeType;

#[CoversClass(ContentNodeRules::class)]
#[CoversClass(ContentNodeType::class)]
#[CoversClass(ContentNodeRejected::class)]
final class ContentNodeRulesTest extends TestCase
{
    private ContentNodeRules $rules;

    protected function setUp(): void
    {
        $this->rules = new ContentNodeRules();
    }

    private function node(ContentNodeType $type, int $depth = 1, string $rootId = '1'): ContentNode
    {
        return new ContentNode(
            id: 'p-' . $type->value . '-' . $depth,
            type: $type,
            parentId: $depth === 0 ? null : '1',
            rootId: $rootId,
            depth: $depth,
            authorId: '42',
            status: 'published',
            visibility: 'public',
            locale: 'en',
        );
    }

    public function testAQuestionIsARoot(): void
    {
        $this->rules->assertCanAttach(ContentNodeType::Question, null);

        self::expectNotToPerformAssertions();
    }

    public function testAQuestionCannotHaveAParent(): void
    {
        $this->expectException(ContentNodeRejected::class);

        $this->rules->assertCanAttach(ContentNodeType::Question, $this->node(ContentNodeType::Question, 0));
    }

    public function testAnAnswerHangsBeneathAQuestion(): void
    {
        $this->rules->assertCanAttach(ContentNodeType::Answer, $this->node(ContentNodeType::Question, 0));

        self::expectNotToPerformAssertions();
    }

    public function testAnAnswerCannotHangBeneathAnAnswer(): void
    {
        $this->expectException(ContentNodeRejected::class);

        $this->rules->assertCanAttach(ContentNodeType::Answer, $this->node(ContentNodeType::Answer, 1));
    }

    public function testAClarificationHangsBeneathAQuestionAnswerOrClarification(): void
    {
        foreach ([ContentNodeType::Question, ContentNodeType::Answer, ContentNodeType::Clarification] as $type) {
            $this->rules->assertCanAttach(ContentNodeType::Clarification, $this->node($type, 1));
        }

        self::expectNotToPerformAssertions();
    }

    public function testAClarificationCannotHangBeneathAComment(): void
    {
        $this->expectException(ContentNodeRejected::class);

        $this->rules->assertCanAttach(ContentNodeType::Clarification, $this->node(ContentNodeType::Comment, 2));
    }

    public function testACommentMayHangBeneathAReply(): void
    {
        $this->rules->assertCanAttach(ContentNodeType::Comment, $this->node(ContentNodeType::Reply, 3));

        self::expectNotToPerformAssertions();
    }

    public function testAReplyHangsBeneathACommentOrAClarification(): void
    {
        $this->rules->assertCanAttach(ContentNodeType::Reply, $this->node(ContentNodeType::Comment, 3));
        $this->rules->assertCanAttach(ContentNodeType::Reply, $this->node(ContentNodeType::Clarification, 2));

        $this->expectException(ContentNodeRejected::class);

        $this->rules->assertCanAttach(ContentNodeType::Reply, $this->node(ContentNodeType::Question, 0));
    }

    public function testACommentDepthLimitIsEnforced(): void
    {
        $this->rules->assertCanAttach(ContentNodeType::Comment, $this->node(ContentNodeType::Reply, 3));

        $this->expectException(ContentNodeRejected::class);

        $this->rules->assertCanAttach(ContentNodeType::Comment, $this->node(ContentNodeType::Reply, 4));
    }
    public function testANonRootTypeWithoutAParentIsRefused(): void
    {
        $this->expectException(ContentNodeRejected::class);

        $this->rules->assertCanAttach(ContentNodeType::Answer, null);
    }

    public function testTheDepthLimitIsEnforced(): void
    {
        // A clarification may sit at depth 3, so a parent at depth 2 is the last acceptable parent.
        $this->rules->assertCanAttach(ContentNodeType::Clarification, $this->node(ContentNodeType::Clarification, 2));

        $this->expectException(ContentNodeRejected::class);

        $this->rules->assertCanAttach(ContentNodeType::Clarification, $this->node(ContentNodeType::Clarification, 3));
    }

    public function testAReplyDepthLimitIsEnforced(): void
    {
        $this->rules->assertCanAttach(ContentNodeType::Reply, $this->node(ContentNodeType::Comment, 4));

        $this->expectException(ContentNodeRejected::class);

        $this->rules->assertCanAttach(ContentNodeType::Reply, $this->node(ContentNodeType::Comment, 5));
    }

    public function testANodeCannotBeMovedBeneathItself(): void
    {
        $this->expectException(ContentNodeRejected::class);

        $this->rules->assertNoCycle('7', ['7']);
    }

    public function testANodeCannotBeMovedBeneathItsDescendant(): void
    {
        $this->expectException(ContentNodeRejected::class);

        $this->rules->assertNoCycle('7', ['9', '7', '1']);
    }

    public function testAMoveToAnUnrelatedParentIsAllowed(): void
    {
        $this->rules->assertNoCycle('7', ['9', '3', '1']);

        self::expectNotToPerformAssertions();
    }

    public function testRootConsistencyIsChecked(): void
    {
        $parent = $this->node(ContentNodeType::Question, 0, '1');
        $child = new ContentNode('2', ContentNodeType::Answer, 'p-question-0', '1', 1, '42', 'published', 'public', 'en');

        $this->rules->assertRootConsistency($child, $parent);

        $this->expectException(ContentNodeRejected::class);

        $this->rules->assertRootConsistency(
            new ContentNode('2', ContentNodeType::Answer, 'p-question-0', '99', 1, '42', 'published', 'public', 'en'),
            $parent
        );
    }

    public function testTheDepthOfAChildMustFollowItsParent(): void
    {
        $parent = $this->node(ContentNodeType::Question, 0, '1');

        $this->expectException(ContentNodeRejected::class);

        $this->rules->assertRootConsistency(
            new ContentNode('2', ContentNodeType::Answer, 'p-question-0', '1', 5, '42', 'published', 'public', 'en'),
            $parent
        );
    }

    public function testStatusTransitionsAreWhitelisted(): void
    {
        $this->rules->assertStatusTransition('draft', 'published');
        $this->rules->assertStatusTransition('published', 'moderated');
        $this->rules->assertStatusTransition('moderated', 'published');
        $this->rules->assertStatusTransition('published', 'deleted');

        $this->expectException(ContentNodeRejected::class);

        $this->rules->assertStatusTransition('published', 'draft');
    }

    public function testADeletedNodeCannotComeBack(): void
    {
        $this->expectException(ContentNodeRejected::class);

        $this->rules->assertStatusTransition('deleted', 'published');
    }

    public function testAnUnknownStatusIsRefused(): void
    {
        $this->expectException(ContentNodeRejected::class);

        $this->rules->assertStatusTransition('draft', 'suspended');
    }

    public function testVisibilityTransitionsAreWhitelisted(): void
    {
        $this->rules->assertVisibilityTransition('public', 'private');
        $this->rules->assertVisibilityTransition('private', 'public');
        $this->rules->assertVisibilityTransition('public', 'unlisted');

        $this->expectException(ContentNodeRejected::class);

        $this->rules->assertVisibilityTransition('public', 'public');
    }

    public function testAnUnknownVisibilityIsRefused(): void
    {
        $this->expectException(ContentNodeRejected::class);

        $this->rules->assertVisibilityTransition('public', 'secret');
    }

    public function testPublicVisibilityIsReported(): void
    {
        self::assertTrue($this->rules->isPublicVisibility('public'));
        self::assertFalse($this->rules->isPublicVisibility('private'));
    }
}
