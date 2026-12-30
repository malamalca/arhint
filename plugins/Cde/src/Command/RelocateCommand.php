<?php
declare(strict_types=1);

namespace Cde\Command;

use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cde\Lib\FileStation;
use Cde\Lib\Location;
use Cde\Lib\StageLayout;
use Cde\Lib\StorageException;
use Cde\Lib\Workflow;

/**
 * Explicit offline recovery after moving a project. No NAS write or account reassignment.
 */
class RelocateCommand extends Command
{
    /**
     * @inheritDoc
     */
    public static function defaultName(): string
    {
        return 'cde relocate';
    }

    /**
     * @inheritDoc
     */
    public function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return parent::buildOptionParser($parser)
            ->setDescription('Check a moved project against its immutable revisions before changing its location.')
            ->addArgument('project', ['required' => true, 'help' => 'Project UUID'])
            ->addArgument('previous', ['required' => true, 'help' => 'Previous HTTPS URL including folder'])
            ->addOption('folder', ['help' => 'New relative project path within the configured company root'])
            ->addOption('apply', ['boolean' => true, 'help' => 'Save the verified location and disable managed SMB']);
    }

    /**
     * @inheritDoc
     */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        /** @var \Cde\Model\Table\SpacesTable $spaces */
        $spaces = $this->fetchTable('Cde.Spaces');
        $id = $args->getArgument('project');
        $space = $spaces->get($id, contain: ['Projects']);
        $previous = rtrim((string)$args->getArgument('previous'), '/');
        $folder = $args->getOption('folder') ?? $space->folder;
        if (
            !is_string($folder) || !Location::validProjectFolder($folder) ||
            hash('sha256', mb_strtolower($previous)) !== $space->location_key
        ) {
            $io->error('Previous project URL does not match the stored location or the new name is invalid.');

            return static::CODE_ERROR;
        }
        try {
            $location = new Location($space->project->owner_id);
            $key = $location->key($folder);
            $root = $location->root . '/' . $folder;
            $io->out('Destination: ' . FileStation::baseUrl() . $root);
            [$linked, $parents] = $spaces->reservedLocations($location);
            $first = explode('/', $folder, 2)[0];
            if (isset($linked[$key]) || isset($parents[$key]) || isset($linked[$location->key($first)])) {
                throw new StorageException('Destination already linked.');
            }
            (new FileStation())->run(function (FileStation $fs) use ($space, $root): void {
                $required = [$root . '/_CDE_STORAGE'];
                foreach (StageLayout::read($space->stages) as $layout) {
                    $required[] = $root . '/' . $layout['folder'] . '/01_WIP';
                }
                foreach ($required as $folder) {
                    foreach ($fs->listing($folder) as $item) {
                        break;
                    }
                }
                $workflow = new Workflow($fs, $root);
                $revisions = $this->fetchTable('Cde.Revisions')->find()->innerJoinWith('Documents')
                    ->where(['Documents.project_id' => $space->project_id]);
                foreach ($revisions as $revision) {
                    fclose($workflow->content($revision));
                }
            });
            if (!$args->getOption('apply')) {
                $io->out('Preview only. Check the destination and WIP files before using --apply.');

                return static::CODE_SUCCESS;
            }
            $spaces->getConnection()->transactional(function () use ($spaces, $space, $folder, $key, $id): void {
                if (
                    !$spaces->updateAll([
                        'folder' => $folder, 'location_key' => $key, 'generation' => $space->generation + 1,
                        'scanned' => null, 'smb_sync' => false, 'smb_report' => null, 'integrity_report' => null,
                        'scan_requested' => true,
                    ], [
                        'project_id' => $id, 'location_key' => $space->location_key, 'generation' => $space->generation,
                    ])
                ) {
                    throw new StorageException('Project settings changed. Retry with writes paused.');
                }
                $this->fetchTable('Cde.Entries')->deleteAll(['project_id' => $id]);
            });
            $io->out('Location updated. Verify files and review DSM account links before enabling SMB.');
        } catch (StorageException $e) {
            $io->error($e->getMessage());

            return static::CODE_ERROR;
        }

        return static::CODE_SUCCESS;
    }
}
