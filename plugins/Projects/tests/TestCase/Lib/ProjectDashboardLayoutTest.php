<?php
declare(strict_types=1);

namespace Projects\Test\TestCase\Lib;

use Cake\TestSuite\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Projects\Lib\ProjectDashboardLayout;

class ProjectDashboardLayoutTest extends TestCase
{
    private const ALL = [
        'state', 'procedures', 'milestones', 'deadlines', 'logs', 'workhours', 'users', 'documents', 'invoices',
    ];

    /**
     * @param array<int, string> $available Panels with data.
     * @param array<int, string> $expected Cells as "class: panels".
     * @return void
     */
    #[DataProvider('layouts')]
    public function testArrange(array $available, array $expected): void
    {
        $cells = array_map(
            fn(array $cell): string => $cell['class'] . ': ' . implode(' ', $cell['panels']),
            ProjectDashboardLayout::arrange($available),
        );
        $this->assertSame($expected, $cells);
    }

    /**
     * @return array<string, array<int, array<int, string>>>
     */
    public static function layouts(): array
    {
        return [
            'nothing' => [[], []],
            'everything' => [self::ALL, [
                'c8: state', 'c4: deadlines', ': procedures', 'c7: milestones', 'c5: logs invoices',
                'c4: documents', 'c4: workhours', 'c4: users',
            ]],
            'only a description' => [['state'], ['wide: state']],
            'description with logs' => [['state', 'logs'], ['c8: state', 'c4: logs']],
            'without milestones' => [['state', 'deadlines', 'documents', 'logs', 'users'], [
                'c8: state', 'c4: deadlines documents', 'c6: logs', 'c6: users',
            ]],
            'one log' => [['logs'], [': logs']],
            'milestones alone' => [['milestones'], ['wide: milestones']],
        ];
    }

    /**
     * Whatever a project has, every panel is shown once and every row is full.
     *
     * @return void
     */
    public function testEveryCombinationHasFullRows(): void
    {
        $widths = ['' => 12, 'wide' => 12, 'c4' => 4, 'c5' => 5, 'c6' => 6, 'c7' => 7, 'c8' => 8];
        $combinations = 1 << count(self::ALL);
        for ($mask = 0; $mask < $combinations; $mask++) {
            $available = array_values(array_filter(
                self::ALL,
                fn(int $index): bool => (bool)($mask & 1 << $index),
                ARRAY_FILTER_USE_KEY,
            ));
            $cells = ProjectDashboardLayout::arrange($available);
            $shown = array_merge(...array_column($cells, 'panels'));
            sort($shown);
            $wanted = $available;
            sort($wanted);
            $this->assertSame($wanted, $shown);

            $row = 0;
            foreach ($cells as $cell) {
                $row += $widths[$cell['class']];
                $this->assertLessThanOrEqual(12, $row, implode(',', $available));
                $row %= 12;
            }
            $this->assertSame(0, $row, implode(',', $available));
        }
    }
}
