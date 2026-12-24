<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\Ai\Queue;

final class AiQueueTest extends TestCase
{
    public function test_a_question_waits_once_and_is_claimed_oldest_first(): void
    {
        $queue = new Queue([]);

        self::assertTrue($queue->add('a', 'material', 'm', 'sys', 'data a', ['type' => 'object'], 100));
        self::assertTrue($queue->add('b', 'material', 'm', 'sys', 'data b', [], 200));
        self::assertTrue($queue->add('a', 'material', 'm', 'sys', 'data a', [], 300));
        self::assertSame(['a'], array_column($queue->claim(1, 400), 'id'));
        self::assertSame(['b'], array_column($queue->claim(5, 400), 'id'), 'a claimed question is not handed out twice');
        self::assertSame([], $queue->claim(5, 401));
    }

    public function test_a_claim_without_answer_opens_again_and_an_answer_ends_it(): void
    {
        $queue = new Queue([]);
        $queue->add('a', 't', 'm', 's', 'd', [], 0);
        $queue->claim(1, 10);

        self::assertSame(['a'], array_column($queue->claim(1, 10 + Queue::CLAIM_SECONDS), 'id'));
        self::assertTrue($queue->fail('a', 'model down'));
        self::assertSame(['a'], array_column($queue->claim(1, 20 + Queue::CLAIM_SECONDS), 'id'));
        self::assertTrue($queue->done('a'));
        self::assertFalse($queue->done('a'));
        self::assertSame([], $queue->stored());
    }

    public function test_old_questions_leave_and_a_full_list_refuses(): void
    {
        $queue = new Queue([]);

        for ($i = 0; $i < Queue::MAX; $i++) {
            self::assertTrue($queue->add('q' . $i, 't', 'm', 's', 'd', [], 1000));
        }

        self::assertFalse($queue->add('one more', 't', 'm', 's', 'd', [], 1000));
        self::assertTrue($queue->add('later', 't', 'm', 's', 'd', [], 1000 + Queue::KEEP_SECONDS));
        self::assertSame(1, count((new Queue($queue->stored()))->stored()));
    }
}
