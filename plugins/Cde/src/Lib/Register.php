<?php
declare(strict_types=1);

namespace Cde\Lib;

use Cake\Core\Configure;
use Cake\Datasource\EntityInterface;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Projects\Model\Entity\Project;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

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
     * Read one level below year directories. On submission recheck only the selected branch.
     *
     * @return list<string>
     */
    public function choices(?string $selection = null): array
    {
        /** @var \Cde\Model\Table\SpacesTable $spaces */
        $spaces = $this->fetchTable('Cde.Spaces');
        [$linked, $parents] = $spaces->reservedLocations($this->location);
        $branch = $selection === null ? null : explode('/', $selection, 2)[0];
        $folders = [];
        foreach ($this->station->listing($this->location->root, true) as $item) {
            $name = $item['name'];
            $key = $this->location->key($name);
            if (($branch !== null && $branch !== $name) || isset($linked[$key])) {
                continue;
            }
            if (!$this->location->isYearFolder($name)) {
                if (!isset($parents[$key])) {
                    $folders[] = $name;
                }
                continue;
            }
            foreach ($this->station->listing($item['path'], true) as $child) {
                $folder = $name . '/' . $child['name'];
                if (Location::validProjectFolder($folder) && !isset($linked[$this->location->key($folder)])) {
                    $folders[] = $folder;
                }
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
        /** @var \Cde\Model\Table\SpacesTable $spaces */
        $spaces = $this->fetchTable('Cde.Spaces');
        if ($spaces->exists(['project_id' => $project->id])) {
            return;
        }
        $conflict = __d('cde', 'The folder {0} already exists. Link it explicitly or check the project name.', $folder);
        [$linked, $parents] = $spaces->reservedLocations($this->location);
        $key = $this->location->key($folder);
        if (isset($linked[$key]) || isset($parents[$key])) {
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
        bool $independent = false,
    ): void {
        $spaces = $this->fetchTable('Cde.Spaces');
        $stages = StageLayout::select([], $codes, $selection, $statuses);
        if (
            !Location::validProjectFolder($folder) || $spaces->exists(['project_id' => $projectId]) ||
            !in_array($folder, $this->choices($folder), true)
        ) {
            throw new StorageException(__d('cde', 'Choose an available folder and at least one stage.'));
        }
        $this->attach($projectId, $folder, $stages, $independent);
    }

    /**
     * Both new and manually linked folders use the same project layout.
     */
    private function attach(string $projectId, string $folder, array $stages, bool $independent = false): void
    {
        $spaces = $this->fetchTable('Cde.Spaces');
        $space = $spaces->newEmptyEntity();
        $space->project_id = $projectId;
        $space->folder = $folder;
        $space->location_key = $this->location->key($folder);
        $space->independent_review = $independent;
        $space->stages = $this->station->provision($this->location->project($space), $stages);
        $spaces->saveOrFail($space);
    }

    /**
     * Provision additions before activating them. Invalidate any scan using the previous layout.
     */
    public function updateStages(
        EntityInterface $space,
        array $codes,
        array $selection,
        array $statuses = [],
        ?bool $independent = null,
    ): void {
        $current = StageLayout::read($space->stages);
        $disabled = StageLayout::read($space->disabled_stages ?? []);
        $restored = array_intersect_key($disabled, array_flip(array_filter($codes, 'is_string')));
        $stages = StageLayout::select($current + $restored, $codes, $selection, $statuses);
        $independent ??= (bool)$space->independent_review;
        if ($current === $stages && $independent === (bool)$space->independent_review) {
            return;
        }
        $project = $this->location->project($space);
        $removed = array_diff_key($current, $stages);
        if (
            $removed && $this->fetchTable('Cde.Documents')->exists([
            'project_id' => $space->project_id, 'stage IN' => array_keys($removed),
            'OR' => ['shared >' => 0, 'published >' => 0],
            ])
        ) {
            throw new StorageException(__d('cde', 'A stage has current releases. Set it to Completed instead.'));
        }
        $stages = $this->station->provision($project, $stages, $current);
        $updated = $this->fetchTable('Cde.Spaces')->updateAll(
            [
                'stages' => $stages, 'generation' => $space->generation + 1,
                'disabled_stages' => array_diff_key($removed + $disabled, $stages),
                'independent_review' => $independent,
            ],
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
     * Match whole path components so PDF does not include PDF-old.
     */
    public static function isExport(string $path, array $stage): bool
    {
        $folders = $stage['exports'] ?? StageLayout::exportFolders($stage);

        return array_any($folders, static fn($folder) => str_starts_with($path, $folder . '/'));
    }

    /**
     * Resolve existing legacy directories once, without creating or changing any NAS files.
     */
    private function discoverExports(string $root, array $stage): array
    {
        $found = [];
        foreach (StageLayout::exportFolders($stage) as $path) {
            try {
                foreach ($this->station->listing($root . '/' . $path) as $item) {
                    break;
                }
                $found[] = $path;
            } catch (StorageException $e) {
                if ($e->getCode() !== 408) {
                    throw $e;
                }
            }
        }

        return $found;
    }

    /**
     * Change only the selected stage, retaining stages outside the manager's scope.
     */
    public function setExportFolder(EntityInterface $space, string $code, string $path, bool $enabled): void
    {
        $stages = StageLayout::read($space->stages);
        $stage = $stages[$code];
        $root = $this->location->project($space) . '/' . $stage['folder'] . '/01_WIP';
        $folders = $stage['exports'] ?? $this->discoverExports($root, $stage);
        if ($enabled) {
            $parent = dirname($path);
            $listing = $this->station->listing($root . ($parent === '.' ? '' : '/' . $parent), true);
            $names = array_column(iterator_to_array($listing, false), 'name');
            if (!in_array(basename($path), $names, true)) {
                throw new StorageException(__d('cde', 'Folder not found.'));
            }
            $folders[] = $path;
        } else {
            $folders = array_diff($folders, [$path]);
        }
        $stages[$code]['exports'] = array_values(array_unique($folders));
        $updated = $this->fetchTable('Cde.Spaces')->updateAll(
            ['stages' => $stages, 'generation' => $space->generation + 1, 'scanned' => null],
            ['project_id' => $space->project_id, 'generation' => $space->generation],
        );
        if (!$updated) {
            throw new StorageException(__d('cde', 'Project settings changed. Reload and try again.'));
        }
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
     * Scan overlapping selections only once, keeping nested selections independent.
     */
    private function exports(string $root, array $stage): iterable
    {
        $folders = StageLayout::exportFolders($stage);
        foreach ($folders as $folder) {
            if (self::isExport($folder, ['exports' => $folders])) {
                continue;
            }
            try {
                $items = $this->browse($root, $stage, $folder, false);
            } catch (StorageException $e) {
                if ($e->getCode() === 408) {
                    continue;
                }
                throw $e;
            }
            uasort($items, static fn($a, $b) => strnatcasecmp($a->path, $b->path));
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

    /**
     * Match only within the same stage, working discipline and file format.
     * The checksum is a hint, never permission to reassign an ID automatically.
     */
    public static function matchKey(string $stage, array $layout, string $path, string $checksum): string
    {
        return implode('/', [
            $stage, DocumentMetadata::discipline($path, $layout),
            strtolower(pathinfo($path, PATHINFO_EXTENSION)), $checksum,
        ]);
    }

    /**
     * Find missing exports whose latest snapshot could be the new file.
     */
    private function missingExports(array $project, array $stages): array
    {
        $missing = [];
        $query = $this->fetchTable('Cde.Documents')->find()
            ->select(['Documents.stage', 'Documents.path', 'checksum' => 'Latest.checksum'])
            ->innerJoin(['Latest' => 'cde_revisions'], [
                'Latest.document_id = Documents.id', 'Latest.number = Documents.latest',
            ])
            ->leftJoin(['Indexed' => 'cde_entries'], [
                'Indexed.project_id = Documents.project_id', 'Indexed.path_key = Documents.path_key',
            ])->where(['Documents.project_id' => $project['project_id'], 'Indexed.id IS' => null]);
        foreach ($query as $doc) {
            $layout = $stages[$doc->stage] ?? null;
            if ($layout && self::isExport($doc->path, $layout) && StageLayout::allows($layout, $doc->path, false)) {
                $missing[self::matchKey($doc->stage, $layout, $doc->path, $doc->checksum)] = true;
            }
        }

        return $missing;
    }

    /**
     * Register stable deliverables in the same transaction as the scan index.
     * Only an explicit submission may create a revision or write to the NAS.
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
        $candidates = [];
        $count = $outages = 0;
        $stages = StageLayout::read($space->stages);
        foreach ($stages as $code => $stage) {
            $wip = $root . '/' . $stage['folder'] . '/01_WIP';
            if (!isset($stage['exports'])) {
                $stages[$code]['exports'] = $stage['exports'] = $this->discoverExports($wip, $stage);
            }
            foreach ($this->exports($wip, $stage) as $item) {
                $key = hash('sha256', $code . '/' . $item->path);
                $entry = $previous[$key] ?? $entries->newEmptyEntity();
                unset($previous[$key]);
                if ($entry->isNew() || $entry->size !== $item->size || $entry->mtime !== $item->mtime) {
                    $entry->observed = $now;
                    $entry->checksum = null;
                }
                $entry->patch($project + ['stage' => $code, 'path_key' => $key] + (array)$item);
                // Observe unchanged size and mtime for a full local interval even if the NAS clock is ahead.
                $entry->ready = $entry->observed <= $now - $wait;
                $entry->read_failed = false;
                if ($entry->ready && ($verifyAll || !$entry->checksum)) {
                    try {
                        $stream = $this->station->download($wip . '/' . $item->path, $item->size, $item->mtime);
                        try {
                            $entry->checksum = FileStation::checksum($stream, $item->size);
                        } finally {
                            fclose($stream);
                        }
                        $outages = 0;
                    } catch (StorageException | ExceptionInterface $e) {
                        // A refused file is skipped. Repeated connection failures mean the NAS is down:
                        // keep the previous index instead of waiting for a timeout on every export.
                        $outages = $e instanceof TransportExceptionInterface ? $outages + 1 : 0;
                        if ($outages >= 3) {
                            throw $e;
                        }
                        $entry->checksum = null;
                        $entry->ready = false;
                        $entry->read_failed = true;
                    }
                }
                if ($entry->ready) {
                    $extension = strtolower(pathinfo($item->path, PATHINFO_EXTENSION));
                    if (StageLayout::active($stage) && in_array($extension, ['pdf', 'ifc', 'ifczip', 'dwg'], true)) {
                        $candidates[$key] = $entry;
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
            $candidates,
            $root,
            $previous,
            $stages,
        ): void {
            $changed = $spaces->updateAll(
                ['generation' => $space->generation + 1, 'scanned' => DateTime::now(), 'scan_requested' => false] +
                    ($stages === $space->stages ? [] : ['stages' => $stages]),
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
            if ($candidates) {
                // Include stable exports indexed before automatic registration was introduced.
                $documents = $this->fetchTable('Cde.Documents');
                foreach ($documents->find()->select(['path_key'])->where($project) as $document) {
                    unset($candidates[$document->path_key]);
                }
                $missing = $candidates ? $this->missingExports($project, $stages) : [];
                $workflow = new Workflow($this->station, $root);
                foreach ($candidates as $entry) {
                    $key = self::matchKey($entry->stage, $stages[$entry->stage], $entry->path, $entry->checksum);
                    if (isset($missing[$key])) {
                        continue;
                    }
                    $workflow->register($entry->project_id, $entry->stage, $entry->path, Journal::SCANNER);
                }
            }
        });

        return $count;
    }
}
