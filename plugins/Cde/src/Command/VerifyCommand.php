<?php
declare(strict_types=1);

namespace Cde\Command;

use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cde\Lib\Integrity;

class VerifyCommand extends Command
{
    /**
     * @inheritDoc
     */
    public static function defaultName(): string
    {
        return 'cde verify';
    }

    /**
     * @inheritDoc
     */
    public function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return parent::buildOptionParser($parser)->setDescription('Verify snapshots and release mirrors, read-only.')
            ->addArgument('project', ['help' => 'Optional project UUID.']);
    }

    /**
     * @inheritDoc
     */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $spaces = $this->fetchTable('Cde.Spaces')->find()->contain(['Projects']);
        if ($args->getArgument('project')) {
            $spaces->where(['Spaces.project_id' => $args->getArgument('project')]);
        }
        $status = static::CODE_ERROR;
        foreach ($spaces as $space) {
            $report = (new Integrity())->run($space);
            $io->out(sprintf('%s: %d verified, %d issues', $space->project_id, $report['checked'], $report['count']));
            foreach ($report['issues'] as [$type, $path]) {
                $io->error($type . ' ' . $path);
            }
            $failed = ($failed ?? false) || $report['count'] > 0;
            $status = $failed ? static::CODE_ERROR : static::CODE_SUCCESS;
        }

        return $status;
    }
}
