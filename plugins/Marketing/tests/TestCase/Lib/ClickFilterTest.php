<?php
declare(strict_types=1);

namespace Marketing\Test\TestCase\Lib;

use Marketing\Lib\ClickFilter;
use PHPUnit\Framework\TestCase;

class ClickFilterTest extends TestCase
{
    /**
     * @return void
     */
    public function testScanNeedsMultipleMessagesAndLeavesLaterVisitsAlone(): void
    {
        $rows = [];
        foreach (['a' => [2, 7, 45], 'b' => [3, 5], 'c' => [41, 43], 'd' => [1, 7]] as $message => $times) {
            foreach ($times as $i => $seconds) {
                $rows[] = [
                    'id' => $message . $i,
                    'message_id' => $message,
                    'link_id' => $i === 1 ? 'second' : 'first',
                    'user_agent' => 'Browser/113',
                    'created' => sprintf('2026-12-23 18:00:%02d', $seconds),
                    'sent' => '2026-12-23 18:00:00',
                ];
            }
        }
        $reasons = ClickFilter::classify($rows, 2, 5, 2, 30);
        foreach (['a0', 'a1', 'b0', 'b1'] as $id) {
            $this->assertSame('repeated_scan', $reasons[$id]);
        }
        $this->assertArrayNotHasKey('a2', $reasons);
        $this->assertSame('rapid_links', $reasons['c0']);
        $this->assertFalse(ClickFilter::fields($reasons['c1'])['is_bot']);
        $this->assertArrayNotHasKey('d0', $reasons);
        $this->assertSame('rapid_links', ClickFilter::classify($rows, 2, 5, 3, 30)['a0']);
        $this->assertSame([], ClickFilter::classify($rows, 3, 5, 2, 30));
        $this->assertSame([], ClickFilter::classify($rows, 1, 5, 2, 30));
        $this->assertFalse(ClickFilter::fields(ClickFilter::agentReason(''))['is_bot']);
    }
}
