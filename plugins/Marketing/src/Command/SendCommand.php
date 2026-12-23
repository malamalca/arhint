<?php
declare(strict_types=1);

namespace Marketing\Command;

use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Marketing\Lib\SendLock;
use Throwable;

/**
 * Sends the queued e-mails of campaigns; started every minute (config/systemd/arhint-marketing.timer).
 *
 * The hourly heartbeat runs the same once an hour, so campaigns still go out without the timer.
 */
class SendCommand extends Command
{
    /**
     * @return string
     */
    public static function defaultName(): string
    {
        return 'marketing send';
    }

    /**
     * @param \Cake\Console\ConsoleOptionParser $parser Parser.
     * @return \Cake\Console\ConsoleOptionParser
     */
    public function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return parent::buildOptionParser($parser)
            ->setDescription('Start due campaigns and send queued e-mails within the limits of the providers.')
            ->addOption('max-seconds', [
                'help' => 'Longest run in seconds (default Marketing.maxSeconds).',
            ]);
    }

    /**
     * @param \Cake\Console\Arguments $args Arguments.
     * @param \Cake\Console\ConsoleIo $io Console.
     * @return int
     */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $max = $args->getOption('max-seconds');
        try {
            $totals = SendLock::run($max !== null ? (int)$max : null, function (string $line) use ($io): void {
                $io->verbose($line);
            });
        } catch (Throwable $e) {
            $io->error('Marketing send failed: ' . $e->getMessage());

            return static::CODE_ERROR;
        }
        if ($totals === null) {
            $io->verbose('Another run is sending; nothing to do.');

            return static::CODE_SUCCESS;
        }
        $io->verbose(sprintf(
            'Sent %d, failed %d, retry later %d, skipped %d, campaigns finished %d.',
            $totals['sent'],
            $totals['failed'],
            $totals['retried'],
            $totals['skipped'],
            $totals['finished'],
        ));

        return static::CODE_SUCCESS;
    }
}
