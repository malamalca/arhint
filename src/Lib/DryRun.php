<?php
declare(strict_types=1);

namespace App\Lib;

/**
 * Marks work that runs inside a database transaction which is always rolled back (the `dry_run` of an MCP
 * writing tool). Code with effects a rollback cannot undo — a FURS tax confirmation, a queued job, an email —
 * checks `DryRun::active()` and skips those effects.
 */
final class DryRun
{
    /**
     * Nesting depth of running dry runs.
     *
     * @var int
     */
    private static int $depth = 0;

    /**
     * Whether a dry run is in progress.
     *
     * @return bool
     */
    public static function active(): bool
    {
        return self::$depth > 0;
    }

    /**
     * Run work as a dry run.
     *
     * @template T
     * @param callable(): T $work Work.
     * @return T
     */
    public static function run(callable $work): mixed
    {
        self::$depth++;
        try {
            return $work();
        } finally {
            self::$depth--;
        }
    }
}
