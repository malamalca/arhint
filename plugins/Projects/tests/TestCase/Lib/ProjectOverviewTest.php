<?php
declare(strict_types=1);

namespace Projects\Test\TestCase\Lib;

use Cake\TestSuite\TestCase;
use Projects\Lib\ProjectOverview;

class ProjectOverviewTest extends TestCase
{
    /**
     * @return void
     */
    public function testHeadlineShowsTheNextDeadlineAndCountsTheOverdue(): void
    {
        $overdue = ['date' => '2026-12-01', 'days' => -24];
        $near = ['date' => '2027-01-04', 'days' => 10];
        $far = ['date' => '2027-12-01', 'days' => 341];
        $undated = ['date' => null, 'days' => null];

        $this->assertNull(ProjectOverview::headline([]));
        $this->assertNull(ProjectOverview::headline([$far, $undated]));
        $this->assertSame(['next' => null, 'overdue' => 1], ProjectOverview::headline([$overdue, $undated]));
        $this->assertSame(['next' => '2027-01-04', 'overdue' => 1], ProjectOverview::headline([$overdue, $near, $far]));
    }
}
