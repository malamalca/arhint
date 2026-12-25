<?php
declare(strict_types=1);

namespace Projects\Lib;

/**
 * Places the panels of the project page into a grid of twelve columns. Only panels with data take part, so a project
 * with little data gets a full page without gaps.
 */
class ProjectDashboardLayout
{
    /** Panels in the order in which they fill the remaining rows. */
    private const ORDER = ['deadlines', 'logs', 'invoices', 'documents', 'workhours', 'users'];

    /** Most panels in the column beside the state of the project. */
    private const MAX_SIDE = 2;

    /**
     * @param array<int, string> $available Keys of the panels that have something to show.
     * @return array<int, array{class: string, panels: array<int, string>}> Cells of the grid; the panels of a cell are
     *   stacked.
     */
    public static function arrange(array $available): array
    {
        $cells = [];
        $take = function (array $keys, int $limit) use (&$available): array {
            $taken = array_slice(array_values(array_intersect($keys, $available)), 0, $limit);
            $available = array_values(array_diff($available, $taken));

            return $taken;
        };
        $hasMilestones = in_array('milestones', $available, true);

        if ($take(['state'], 1)) {
            // Without milestones the short lists fill the column beside the summary.
            $side = $take($hasMilestones ? ['deadlines'] : ['deadlines', 'documents', 'users'], self::MAX_SIDE);
            if (!$side && !$hasMilestones) {
                $side = $take(['logs'], 1);
            }
            $cells = array_merge($cells, self::pair('state', $side, 'c8', 'c4'));
        }
        if ($take(['procedures'], 1)) {
            $cells[] = ['class' => '', 'panels' => ['procedures']];
        }
        if ($take(['milestones'], 1)) {
            $side = $take(['logs', 'invoices'], 2) ?: $take(['documents', 'users', 'workhours'], 1);
            $cells = array_merge($cells, self::pair('milestones', $side, 'c7', 'c5'));
        }

        $rest = array_merge(
            array_values(array_intersect(self::ORDER, $available)),
            array_values(array_diff($available, self::ORDER)),
        );
        $count = count($rest);
        foreach ($rest as $index => $key) {
            $cells[] = ['class' => self::restClass($index, $count), 'panels' => [$key]];
        }

        return $cells;
    }

    /**
     * A panel with the column beside it; without the column it takes the full width.
     *
     * @param string $main Key of the panel.
     * @param array<int, string> $side Keys of the panels in the column.
     * @param string $mainClass Class of the panel.
     * @param string $sideClass Class of the column.
     * @return array<int, array{class: string, panels: array<int, string>}>
     */
    private static function pair(string $main, array $side, string $mainClass, string $sideClass): array
    {
        if (!$side) {
            return [['class' => 'wide', 'panels' => [$main]]];
        }

        return [
            ['class' => $mainClass, 'panels' => [$main]],
            ['class' => $sideClass, 'panels' => $side],
        ];
    }

    /**
     * Width of a remaining panel, so that every row is full.
     *
     * @param int $index Position of the panel.
     * @param int $count Number of the remaining panels.
     * @return string
     */
    private static function restClass(int $index, int $count): string
    {
        // Panels before the last pairs go in threes; a single panel takes the full row.
        $pairs = match ($count % 3) {
            0 => 0,
            1 => $count === 1 ? 0 : 4,
            default => 2,
        };

        return match (true) {
            $count === 1 => '',
            $index < $count - $pairs => 'c4',
            default => 'c6',
        };
    }
}
