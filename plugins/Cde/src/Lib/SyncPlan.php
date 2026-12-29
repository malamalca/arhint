<?php
declare(strict_types=1);

namespace Cde\Lib;

use Cake\Core\Configure;
use Cake\Datasource\EntityInterface;
use Cake\ORM\Locator\LocatorAwareTrait;

final class SyncPlan
{
    use LocatorAwareTrait;

    /**
     * Only the digest of the private agent token belongs in Arhint.
     */
    public static function key(string $company): ?string
    {
        $key = Configure::read('Cde.syncKeys.' . $company);

        return is_string($key) && preg_match('/^[a-f0-9]{64}$/D', $key) ? $key : null;
    }

    /**
     * Build the same deterministic plan for the admin page, the agent and its acknowledgement.
     */
    public static function project(EntityInterface $space, array $rows): array
    {
        $accounts = $groups = [];
        foreach ($rows as $row) {
            $account = $row['account'];
            if (!$account) {
                continue;
            }
            $accounts[$account->id] = $account->username;
            foreach ($row['grants'] as $grant) {
                $name = $grant['group'];
                if (isset($groups[$name]) && $groups[$name]['path'] !== $grant['path']) {
                    throw new StorageException('Conflicting SMB group names.');
                }
                $groups[$name]['path'] = $grant['path'];
                $groups[$name]['accounts'][] = $account->id;
            }
        }
        ksort($accounts);
        ksort($groups);
        foreach (array_keys($groups) as $name) {
            sort($groups[$name]['accounts']);
        }
        $protected = ['_CDE_STORAGE'];
        foreach (StageLayout::read($space->stages) as $stage) {
            $protected[] = $stage['folder'] . '/02_SHARED';
            $protected[] = $stage['folder'] . '/03_PUBLISHED';
        }
        $plan = [
            'protected' => $protected,
            'id' => $space->project_id, 'folder' => $space->folder, 'enabled' => (bool)$space->smb_sync,
            'accounts' => (object)$accounts, 'groups' => (object)$groups,
        ];
        $plan['version'] = hash('sha256', $space->location_key . json_encode($plan, JSON_THROW_ON_ERROR));

        return $plan;
    }

    /**
     * Include disabled and inactive projects so that the NAS can withdraw previous access.
     * If no project matches the configured server and root, refuse the plan and keep existing grants.
     */
    public function company(string $company): array
    {
        $location = new Location($company);
        $spaces = $this->fetchTable('Cde.Spaces')->find()->contain(['Projects'])
            ->where(['Projects.owner_id' => $company])->orderByAsc('Spaces.project_id');
        $projects = [];
        $valid = 0;
        $planner = new PermissionPlan();
        foreach ($spaces as $space) {
            try {
                $location->project($space);
                $rows = $planner->participants($space->project, StageLayout::read($space->stages));
                $projects[] = self::project($space, $rows);
                $valid++;
            } catch (StorageException) {
                // A disabled, empty plan retires previous grants without sending an invalid path to DSM.
                $projects[] = [
                    'id' => $space->project_id, 'folder' => '_disabled_' . $space->project_id,
                    'enabled' => false, 'invalid' => true, 'accounts' => (object)[], 'groups' => (object)[],
                    'version' => hash('sha256', 'disabled:' . $space->project_id . $space->location_key),
                ];
            }
        }
        if ($projects && !$valid) {
            // A mistyped URL or root must not withdraw access from the whole company.
            throw new StorageException(__d('cde', 'Check the project folder configuration.'));
        }

        return [
            'schema' => 1, 'company' => $company, 'root' => $location->root,
            'projects' => $projects, 'issued' => time(),
        ];
    }

    /**
     * Accept only current, complete, typed acknowledgements. Never render DSM command output in the UI.
     */
    public function acknowledge(array $plan, array $reports): bool
    {
        if (count($plan['projects']) !== count($reports)) {
            return false;
        }
        $updates = [];
        foreach ($plan['projects'] as $project) {
            $report = $reports[$project['id']] ?? null;
            $statuses = $report['accounts'] ?? null;
            $mode = $report['mode'] ?? null;
            if (
                ($report['version'] ?? null) !== $project['version'] ||
                !in_array($mode, ['preview', 'applied', 'disabled', 'error'], true) ||
                ($mode === 'applied' && !$project['enabled']) || ($mode === 'disabled' && $project['enabled']) ||
                !is_array($statuses) || count($statuses) !== count((array)$project['accounts'])
            ) {
                return false;
            }
            foreach ($project['accounts'] as $id => $username) {
                if (!in_array($statuses[$id] ?? null, ['verified', 'missing', 'blocked', 'changed', 'error'], true)) {
                    return false;
                }
            }
            $checks = $report['protected'] ?? [];
            if (!is_array($checks)) {
                return false;
            }
            foreach ($checks as $path => $check) {
                if (
                    !in_array($path, $project['protected'], true) ||
                    !in_array($check, ['clear', 'risk', 'unknown'], true)
                ) {
                    return false;
                }
            }
            $updates[$project['id']] = [
                'protected' => $checks,
                'version' => $project['version'], 'mode' => !empty($project['invalid']) ? 'error' : $mode,
                'accounts' => $statuses, 'time' => time(),
            ];
        }
        $spaces = $this->fetchTable('Cde.Spaces');
        $spaces->getConnection()->transactional(function () use ($spaces, $updates): void {
            foreach ($updates as $id => $report) {
                $spaces->updateAll(['smb_report' => $report], ['project_id' => $id]);
            }
        });

        return true;
    }
}
