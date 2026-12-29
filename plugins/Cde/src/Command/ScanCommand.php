<?php
declare(strict_types=1);

namespace Cde\Command;

use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cde\Lib\FileStation;
use Cde\Lib\Location;
use Cde\Lib\Register;
use Cde\Lib\StorageException;
use Throwable;

class ScanCommand extends Command
{
    /**
     * @inheritDoc
     */
    public static function defaultName(): string
    {
        return 'cde scan';
    }

    /**
     * @inheritDoc
     */
    public function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return parent::buildOptionParser($parser)
            ->setDescription('Scan File Station export folders for linked projects.')
            ->addArgument('project', ['help' => 'Optional project UUID.']);
    }

    /**
     * @inheritDoc
     */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $query = $this->fetchTable('Cde.Spaces')->find()->contain(['Projects'])
            ->where(['Projects.active' => true]);
        if ($args->getArgument('project')) {
            $query->where(['Spaces.project_id' => $args->getArgument('project')]);
        }
        $result = static::CODE_SUCCESS;
        foreach ($query as $space) {
            if (!$space->stages) {
                continue;
            }
            try {
                $location = new Location($space->project->owner_id);
                $full = (bool)$space->scan_requested;
                $count = (new FileStation())->run(
                    fn(FileStation $fs): int => (new Register($fs, $location))->scan($space, time(), $full),
                );
                $io->out($space->project_id . ': ' . $count . ' stable exports');
            } catch (Throwable $e) {
                $message = $e instanceof StorageException ? $e->getMessage() : 'Scan failed';
                $io->error($space->project_id . ': ' . $message);
                $result = static::CODE_ERROR;
            }
        }

        return $result;
    }
}
