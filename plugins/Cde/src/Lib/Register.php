<?php
declare(strict_types=1);

namespace Cde\Lib;

use Cake\Core\Configure;
use Cake\Datasource\EntityInterface;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Projects\Model\Entity\Project;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/**
 * Browse working files live. Only export deliverables have a persistent scan index.
 */
final class Register
{
    use LocatorAwareTrait;

    /**
     * Use one authenticated session for a project operation.
     */
    public function __construct(private FileStation $station, private Location $location)
    {
    }

    /**
     * @return list<string>
     */
    public function choices(): array
    {
        $taken = $this->fetchTable('Cde.Spaces')->find()->select(['location_key'])
            ->all()->extract('location_key')->toArray();
        $folders = [];
        foreach ($this->station->listing($this->location->root, true) as $item) {
            if (!in_array($this->location->key($item['name']), $taken, true)) {
                $folders[] = $item['name'];
            }
        }

        return $folders;
    }

    /**
     * Derive the new folder on the server. Existing folders require explicit linking.
     */
    public function create(Project $project): void
    {
        $folder = Location::projectSlug($project->no, $project->title);
        $spaces = $this->fetchTable('Cde.Spaces');
        if ($spaces->exists(['project_id' => $project->id])) {
            return;
        }
        $conflict = __d('cde', 'The folder {0} already exists. Link it explicitly or check the project name.', $folder);
        if ($spaces->exists(['location_key' => $this->location->key($folder)])) {
            throw new StorageException($conflict);
        }
        foreach ($this->station->listing($this->location->root) as $entry) {
            if (strcasecmp($entry['name'], $folder) === 0) {
                throw new StorageException($conflict);
            }
        }
        $this->station->createProjectFolder($this->location->root, $folder);
        $this->attach($project->id, $folder, []);
    }

    /**
     * Revalidate the selected folder and persist the stage layout after provisioning.
     */
    public function link(
        string $projectId,
        string $folder,
        array $codes,
        ?array $selection = null,
        array $statuses = [],
    ): void {
        $spaces = $this->fetchTable('Cde.Spaces');
        $stages = StageLayout::select([], $codes, $selection, $statuses);
        if ($spaces->exists(['project_id' => $projectId]) || !in_array($folder, $this->choices(), true)) {
            throw new StorageException(__d('cde', 'Choose an available folder and at least one stage.'));
        }
        $this->attach($projectId, $folder, $stages);
    }

    /**
     * Both new and manually linked folders use the same project layout.
     */
    private function attach(string $projectId, string $folder, array $stages): void
    {
        $spaces = $this->fetchTable('Cde.Spaces');
        $space = $spaces->newEmptyEntity();
        $space->project_id = $projectId;
        $space->folder = $folder;
        $space->location_key = $this->location->key($folder);
        $space->stages = $stages;
        $this->station->provision($this->location->project($space), $stages);
        $spaces->saveOrFail($space);
    }

    /**
     * Provision additions before activating them. Invalidate any scan using the previous layout.
     */
    public function updateStages(EntityInterface $space, array $codes, array $selection, array $statuses = []): void
    {
        $current = StageLayout::read($space->stages);
        $stages = StageLayout::select($current, $codes, $selection, $statuses);
        if ($current === $stages) {
            return;
        }
        $project = $this->location->project($space);
        $this->station->provision($project, $stages, $current);
        $updated = $this->fetchTable('Cde.Spaces')->updateAll(
            ['stages' => $stages, 'generation' => $space->generation + 1],
            ['project_id' => $space->project_id, 'generation' => $space->generation],
        );
        if (!$updated) {
            throw new StorageException(__d('cde', 'Project settings changed. Reload and try again.'));
        }
        try {
            $this->station->removeUnusedFolders($project, $current, $stages);
        } catch (StorageException | ExceptionInterface) {
            throw new StorageException(__d('cde', 'Settings saved. Some empty folders could not be removed.'));
        }
    }

    /**
     * Both the standard 05_EXPORT folder and existing EXPORT folders are supported.
     */
    public static function isExport(string $path, array $stage): bool
    {
        $parts = explode('/', dirname($path));
        if (in_array($parts[0], $stage['disciplines'], true)) {
            array_shift($parts);
        }

        return in_array($parts[0] ?? '', ['05_EXPORT', 'EXPORT'], true);
    }

    /**
     * Apply the same exclusions to listings, direct file links and submissions.
     */
    public static function workingFile(string $path): bool
    {
        return Location::validPath($path) &&
            !preg_match('/\.(tmp|temp|part|partial|crdownload|download|bak|lck|dwl2?|sv\$|bpn)$|~$/i', $path) &&
            !in_array(strtolower(basename($path)), ['thumbs.db', 'desktop.ini'], true);
    }

    /**
     * No database writes on page visits. Recurse only for search, models or an export subtree.
     */
    public function browse(string $root, array $stage, string $folder, bool $recursive): array
    {
        $items = [];
        $this->walk($items, $root, $stage, $folder, $recursive);
        ksort($items, SORT_NATURAL | SORT_FLAG_CASE);

        return $items;
    }

    /**
     * Enumerate only the requested directory and its permitted descendants.
     */
    private function walk(array &$items, string $root, array $stage, string $folder, bool $recursive): void
    {
        if (substr_count($folder, '/') > 48) {
            throw new StorageException(__d('cde', 'The WIP folder exceeds the scan limit.'));
        }
        foreach ($this->station->listing(rtrim($root . '/' . $folder, '/')) as $item) {
            if (count($items) >= 100000) {
                throw new StorageException(__d('cde', 'The WIP folder exceeds the scan limit.'));
            }
            $path = ($folder === '' ? '' : $folder . '/') . $item['name'];
            $isFolder = $item['isdir'];
            if (!StageLayout::allows($stage, $path, $isFolder) || (!$isFolder && !self::workingFile($path))) {
                continue;
            }
            $size = $item['additional']['size'] ?? null;
            $mtime = $item['additional']['time']['mtime'] ?? null;
            if (!$isFolder && (!is_int($size) || $size < 0 || !is_int($mtime))) {
                throw new StorageException(__d('cde', 'Missing File Station metadata.'));
            }
            if (!$isFolder && !$size) {
                continue;
            }
            $items[$path] = (object)[
                'path' => $path, 'is_folder' => $isFolder, 'size' => $size, 'mtime' => $mtime,
            ];
            if ($isFolder && $recursive) {
                $this->walk($items, $root, $stage, $path, true);
            }
        }
    }

    /**
     * Probe optional export directories directly. A missing nested directory or partial
     * listing aborts the scan instead of removing entries from the last good index.
     */
    private function exports(string $root, array $stage): iterable
    {
        foreach (['', ...$stage['disciplines']] as $discipline) {
            foreach (['05_EXPORT', 'EXPORT'] as $name) {
                $folder = ltrim($discipline . '/' . $name, '/');
                try {
                    $items = $this->browse($root, $stage, $folder, false);
                } catch (StorageException $e) {
                    if ($e->getCode() === 408) {
                        continue;
                    }
                    throw $e;
                }
                foreach ($items as $item) {
                    if ($item->is_folder) {
                        $this->walk($items, $root, $stage, $item->path, true);
                    }
                }
                foreach ($items as $item) {
                    if (!$item->is_folder) {
                        yield $item;
                    }
                }
            }
        }
    }

    /**
     * Hash newly stable exports before committing the index. Scanning never registers
     * documents, creates revisions or writes any files on the NAS.
     */
    public function scan(EntityInterface $space, int $now, bool $verifyAll = false): int
    {
        $root = $this->location->project($space);
        $spaces = $this->fetchTable('Cde.Spaces');
        $entries = $this->fetchTable('Cde.Entries');
        $project = ['project_id' => $space->project_id];
        $previous = $entries->find()->where($project)->all()->indexBy('path_key')->toArray();
        $wait = max(1, (int)Configure::read('Cde.stableSeconds', 60));
        $changes = [];
        $count = 0;
        foreach (StageLayout::read($space->stages) as $code => $stage) {
            $wip = $root . '/' . $stage['folder'] . '/01_WIP';
            foreach ($this->exports($wip, $stage) as $item) {
                $key = hash('sha256', $code . '/' . $item->path);
                $entry = $previous[$key] ?? $entries->newEmptyEntity();
                unset($previous[$key]);
                if ($entry->isNew() || $entry->size !== $item->size || $entry->mtime !== $item->mtime) {
                    $entry->observed = $now;
                    $entry->checksum = null;
                }
                $entry->patch($project + ['stage' => $code, 'path_key' => $key] + (array)$item);
                $entry->ready = max($entry->observed, $entry->mtime) <= $now - $wait;
                if ($entry->ready) {
                    if ($verifyAll || !$entry->checksum) {
                        $stream = $this->station->download($wip . '/' . $item->path, $item->size, $item->mtime);
                        try {
                            $entry->checksum = FileStation::checksum($stream, $item->size);
                        } finally {
                            fclose($stream);
                        }
                    }
                    $count++;
                }
                if ($entry->isDirty()) {
                    $changes[] = $entry;
                }
            }
        }
        $spaces->getConnection()->transactional(function () use (
            $space,
            $spaces,
            $entries,
            $project,
            $changes,
            $previous,
        ): void {
            $changed = $spaces->updateAll(
                ['generation' => $space->generation + 1, 'scanned' => DateTime::now()],
                $project + ['generation' => $space->generation, 'location_key' => $space->location_key],
            );
            if (!$changed) {
                throw new StorageException(__d('cde', 'A concurrent scan finished first.'));
            }
            foreach ($changes as $entry) {
                $entries->saveOrFail($entry, ['atomic' => false]);
            }
            foreach (array_chunk(array_keys($previous), 500) as $keys) {
                $entries->deleteAll($project + ['path_key IN' => $keys]);
            }
        });

        return $count;
    }
}
