<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Jobs;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Jobs\Job;
use QuestionAnswer\Contracts\Jobs\JobHandler;
use QuestionAnswer\Core\Jobs\JobRegistry;
use QuestionAnswer\Core\Jobs\UnknownJobType;
use RuntimeException;

#[CoversClass(JobRegistry::class)]
#[CoversClass(UnknownJobType::class)]
final class JobRegistryTest extends TestCase
{
    private function handler(string $type, ?callable $onHandle = null): JobHandler
    {
        return new class ($type, $onHandle) implements JobHandler {
            public function __construct(
                private readonly string $type,
                private readonly mixed $onHandle,
            ) {
            }

            public function supports(): string
            {
                return $this->type;
            }

            public function handle(Job $job): void
            {
                if (is_callable($this->onHandle)) {
                    ($this->onHandle)($job);
                }
            }
        };
    }

    public function testAHandlerRunsForItsType(): void
    {
        $seen = null;
        $registry = new JobRegistry();
        $registry->register($this->handler('mail.deliver', static function (Job $job) use (&$seen): void {
            $seen = $job->type;
        }));

        $registry->run(new Job(type: 'mail.deliver'));

        self::assertSame('mail.deliver', $seen);
    }

    public function testAnUnknownTypeIsRefusedRatherThanIgnored(): void
    {
        $this->expectException(UnknownJobType::class);

        (new JobRegistry())->run(new Job(type: 'nobody.registered'));
    }

    public function testTheSameTypeCannotBeRegisteredTwice(): void
    {
        $registry = new JobRegistry();
        $registry->register($this->handler('a.b'));

        $this->expectException(InvalidArgumentException::class);

        $registry->register($this->handler('a.b'));
    }

    public function testAnEmptyTypeIsRejected(): void
    {
        $handler = new class implements JobHandler {
            public function supports(): string
            {
                return '';
            }

            public function handle(Job $job): void
            {
            }
        };

        $this->expectException(InvalidArgumentException::class);

        (new JobRegistry())->register($handler);
    }

    public function testHasAndTypesReflectWhatIsRegistered(): void
    {
        $registry = new JobRegistry();
        $registry->register($this->handler('mail.deliver'));
        $registry->register($this->handler('seo.sitemap.rebuild'));

        self::assertTrue($registry->has('mail.deliver'));
        self::assertFalse($registry->has('cleanup.prune'));
        self::assertSame(['mail.deliver', 'seo.sitemap.rebuild'], $registry->types());
    }

    public function testAHandlerFailurePropagatesWithItsType(): void
    {
        $registry = new JobRegistry();
        $registry->register($this->handler('mail.deliver', static function (): void {
            throw new RuntimeException('smtp timeout');
        }));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('smtp timeout');

        $registry->run(new Job(type: 'mail.deliver'));
    }
}
