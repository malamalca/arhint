<?php
declare(strict_types=1);

namespace Cde\Lib;

use Cake\Datasource\EntityInterface;
use Cake\ORM\Locator\LocatorAwareTrait;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/**
 * Read-only reconciliation. Never replace a file or infer a new authorization from a NAS listing.
 */
final class Integrity
{
    use LocatorAwareTrait;

    private array $issues = [];
    private int $count = 0;
    private int $checked = 0;
    private int $httpFailures = 0;

    /**
     * Stop after three consecutive HTTP failures to bound time spent on an outage.
     */
    private function httpFailure(ExceptionInterface $error): void
    {
        if (++$this->httpFailures >= 3) {
            throw new StorageException(__d('cde', 'Check incomplete'), 0, $error);
        }
    }

    /**
     * Cap the persisted examples, keeping the total count.
     */
    private function problem(string $kind, string $path): void
    {
        $this->count++;
        if (count($this->issues) < 100) {
            $this->issues[] = [$kind, $path];
        }
    }

    /**
     * Detect files without corresponding DB records, including interrupted writes.
     */
    private function inventory(FileStation $fs, string $root, string $path, array &$expected, int $depth = 0): void
    {
        if ($depth > 32) {
            $this->problem('incomplete', $path);

            return;
        }
        try {
            foreach ($fs->listing($root . '/' . $path) as $entry) {
                $name = $path . '/' . $entry['name'];
                if ($entry['isdir'] && in_array($name, ['_CDE_STORAGE/_TRASH', '_CDE_STORAGE/_WITHDRAWN'], true)) {
                    continue;
                }
                if ($entry['isdir']) {
                    $this->inventory($fs, $root, $name, $expected, $depth + 1);
                } elseif (!isset($expected[$name])) {
                    $this->problem('unregistered', $name);
                }
            }
            $this->httpFailures = 0;
        } catch (ExceptionInterface $error) {
            $this->problem('incomplete', $path);
            $this->httpFailure($error);
        } catch (StorageException $error) {
            if ($this->httpFailures >= 3) {
                throw $error;
            }
            $this->httpFailures = 0;
            $this->problem('incomplete', $path);
        }
    }

    /**
     * Reconcile every historical snapshot and both independent current release pointers.
     */
    private function inspect(FileStation $fs, EntityInterface $space, string $root): void
    {
        $stages = StageLayout::read($space->stages);
        $expected = [];
        $areas = ['_CDE_STORAGE'];
        $states = ['shared' => '02_SHARED', 'published' => '03_PUBLISHED'];
        foreach ($stages as $layout) {
            foreach ($states as $directory) {
                $areas[] = $layout['folder'] . '/' . $directory;
            }
        }
        $documents = $this->fetchTable('Cde.Documents')->find()->contain(['Revisions'])
            ->where(['Documents.project_id' => $space->project_id, 'Documents.latest >' => 0]);
        foreach ($documents as $doc) {
            $numbers = [];
            foreach ($doc->revisions as $revision) {
                $numbers[$revision->number] = $revision;
                $path = $revision->storage_path;
                if (
                    !Location::validPath($path) || !str_starts_with($path, '_CDE_STORAGE/' . $doc->stage . '/') ||
                    isset($expected[$path]) || $revision->number > $doc->latest
                ) {
                    $this->problem('record', $path);

                    continue;
                }
                $expected[$path] = $revision;
            }
            if (count($numbers) !== $doc->latest || !isset($numbers[$doc->latest])) {
                $this->problem('record', $doc->path);
            }
            foreach ($states as $state => $directory) {
                $number = $doc->get($state);
                if (!$number) {
                    continue;
                }
                $release = $numbers[$number] ?? null;
                if (!$release || !$release->get($state . '_at') || !$release->get($state . '_by')) {
                    $this->problem('record', $doc->path);

                    continue;
                }
                if (!isset($stages[$doc->stage])) {
                    $this->problem('inactive', $doc->stage . '/' . $doc->path);

                    continue;
                }
                $target = $stages[$doc->stage]['folder'] . '/' . $directory . '/' . Workflow::destination($doc);
                if (!Location::validPath($target) || isset($expected[$target])) {
                    $this->problem('record', $target);

                    continue;
                }
                $expected[$target] = $release;
            }
        }
        foreach ($expected as $path => $revision) {
            try {
                $stream = $fs->download($root . '/' . $path, $revision->size, null);
                try {
                    $actual = FileStation::checksum($stream, $revision->size);
                    if ($actual !== $revision->checksum) {
                        $this->problem('checksum', $path);
                    } else {
                        $this->checked++;
                    }
                } finally {
                    fclose($stream);
                }
                $this->httpFailures = 0;
            } catch (ExceptionInterface $error) {
                $this->problem('unreadable', $path);
                $this->httpFailure($error);
            } catch (StorageException) {
                $this->httpFailures = 0;
                $this->problem('unreadable', $path);
            }
        }
        foreach ($areas as $area) {
            $this->inventory($fs, $root, $area, $expected);
        }
    }

    /**
     * Store the last attempt including incomplete or failed runs.
     */
    public function run(EntityInterface $space): array
    {
        $this->issues = [];
        $this->checked = $this->count = $this->httpFailures = 0;
        try {
            $root = (new Location($space->project->owner_id))->project($space);
            (new FileStation())->run(fn(FileStation $fs) => $this->inspect($fs, $space, $root));
        } catch (StorageException) {
            $this->problem('incomplete', $space->folder);
        }
        $report = [
            'time' => time(), 'checked' => $this->checked, 'count' => $this->count, 'issues' => $this->issues,
        ];
        $this->fetchTable('Cde.Spaces')->updateAll(['integrity_report' => $report], [
            'project_id' => $space->project_id, 'location_key' => $space->location_key,
        ]);

        return $report;
    }
}
