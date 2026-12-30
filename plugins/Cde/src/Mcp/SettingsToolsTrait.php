<?php
declare(strict_types=1);

namespace Cde\Mcp;

use App\Mcp\Exception\ToolException;
use Cake\Database\Expression\QueryExpression;
use Cake\Http\Exception\ForbiddenException;
use Cde\Lib\FileStation;
use Cde\Lib\Integrity;
use Cde\Lib\Location;
use Cde\Lib\Register;
use Cde\Lib\StageLayout;
use Cde\Lib\StorageException;
use Projects\Lib\CdeRole;
use Projects\Policy\ProjectPolicy;

trait SettingsToolsTrait
{
    /**
     * Require project administration for every storage or SMB configuration request.
     */
    private function settings(string $name, array $args): array
    {
        if (!(new ProjectPolicy())->canUser($this->user, $this->project)) {
            throw new ForbiddenException();
        }
        $id = $this->project->id;
        $space = $this->space;
        if ($name === 'get_cde_settings') {
            $folders = [];
            if (!$space) {
                $location = new Location($this->project->owner_id);
                $folders = (new FileStation())->run(fn($fs) => (new Register($fs, $location))->choices());
            }

            return [
                'version' => $this->settingsVersion(), 'stages' => $this->stages, 'folders' => $folders,
                'available_stages' => CdeRole::stages(), 'disciplines' => CdeRole::disciplines(),
                'space' => $space?->extract([
                    'folder', 'disabled_stages', 'independent_review', 'scan_requested', 'scanned', 'integrity_report',
                ]),
            ];
        }
        if ($name === 'configure_cde_space') {
            return $this->configure($args);
        }
        if ($name === 'create_cde_space') {
            if ($space) {
                throw new ToolException('This project already has a linked folder.');
            }
            $location = new Location($this->project->owner_id);
            if (!$this->preview) {
                (new FileStation())->run(fn($fs) => (new Register($fs, $location))->create($this->project));
            }

            return ['folder' => Location::projectSlug($this->project->no, $this->project->title)];
        }

        $this->linkedSpace();
        if ($name === 'scan_cde_exports') {
            $this->fetchTable('Cde.Spaces')->updateAll([
                'scan_requested' => true, 'generation' => new QueryExpression('generation + 1'),
            ], ['project_id' => $id]);

            return ['scan_requested' => true];
        }
        if ($name === 'verify_cde_storage') {
            if ($this->preview) {
                return ['project_id' => $id, 'action' => 'verify'];
            }
            $linked = $this->fetchTable('Cde.Spaces')->find()->contain(['Projects'])
                ->where(['Spaces.project_id' => $id])->firstOrFail();

            return (new Integrity())->run($linked);
        }
        $data = $this->permissionPlan();
        if ($name === 'get_cde_permissions') {
            $items = [];
            foreach ($data['rows'] as $userId => $row) {
                $items[] = [
                    'user_id' => $userId, 'name' => $row['user']->name, 'role' => $row['role']?->value,
                    'account_id' => $row['account']?->id, 'username' => $row['account']?->username,
                ] + array_intersect_key($row, array_flip(['enabled', 'discipline', 'reason', 'grants']));
            }

            return compact('items') + [
                'version' => $data['plan']['version'], 'enabled' => $space->smb_sync,
                'ready' => $data['ready'], 'configured' => $data['configured'], 'report' => $data['report'],
            ];
        }
        if ($name === 'set_cde_sync') {
            if ($args['version'] !== $data['plan']['version'] || ($args['enabled'] && !$data['ready'])) {
                throw new StorageException(__d('cde', 'Project settings changed. Reload and try again.'));
            }
            $this->fetchTable('Cde.Spaces')->updateAll(['smb_sync' => $args['enabled']], ['project_id' => $id]);

            return $args;
        }
        if ($name !== 'set_cde_account') {
            throw new ForbiddenException();
        }
        $row = $data['rows'][$args['user_id']] ?? throw new ForbiddenException();
        if ($args['enabled'] && ($row['reason'] || !empty($args['unlink']))) {
            throw new ToolException($row['reason'] ?: 'Cannot enable and unlink the same account.');
        }
        /** @var \Cde\Model\Table\SynologyAccountsTable $accounts */
        $accounts = $this->fetchTable('Cde.SynologyAccounts');
        $accounts->saveChoice($row['user'], $id, $row['membershipId'], [
            'enabled' => (string)(int)$args['enabled'], 'unlink' => (string)(int)($args['unlink'] ?? false),
        ] + $args);

        return $args;
    }

    /**
     * Merge partial stage edits with the current layout and preserve disabled stages on restore.
     */
    private function configure(array $args): array
    {
        if ($args['version'] !== $this->settingsVersion()) {
            throw new StorageException(__d('cde', 'Project settings changed. Reload and try again.'));
        }
        $space = $this->space;
        $existing = $this->stages + StageLayout::read($space->disabled_stages ?? []);
        $codes = $statuses = [];
        $selection = array_map(static fn($stage) => $stage['disciplines'], $existing);
        foreach ($args['stages'] as $item) {
            if (
                !is_array($item) || !is_string($item['code'] ?? null) || isset($codes[$item['code']]) ||
                array_diff(array_keys($item), ['code', 'enabled', 'disciplines', 'status']) ||
                !is_bool($item['enabled'] ?? true) || !is_string($item['status'] ?? '') ||
                !is_array($item['disciplines'] ?? []) || !array_is_list($item['disciplines'] ?? [])
            ) {
                throw new ToolException('Invalid or duplicate stage settings.');
            }
            $code = $item['code'];
            if (!array_key_exists($code, CdeRole::stages() + $existing)) {
                throw new ToolException('Unknown stage.');
            }
            $enabled = $item['enabled'] ?? true;
            $codes[$code] = $enabled ? $code : '0';
            $selection[$code] = $item['disciplines'] ?? $selection[$code] ?? CdeRole::disciplines();
            $statuses[$code] = $item['status'] ?? $existing[$code]['status'] ?? 'active';
        }
        $independent = $args['independent_review'] ?? (bool)$space?->independent_review;
        $current = $this->stages + array_intersect_key($existing, array_flip($codes));
        $layout = StageLayout::select($current, $codes, $selection, $statuses);
        if (!$space && !Location::validProjectFolder($args['folder'] ?? '')) {
            throw new ToolException('Choose an available folder from get_cde_settings.');
        }
        if (!$this->preview) {
            $location = new Location($this->project->owner_id);
            (new FileStation())->run(function (FileStation $fs) use (
                $location,
                $space,
                $args,
                $codes,
                $selection,
                $statuses,
                $independent,
            ): void {
                $register = new Register($fs, $location);
                if ($space) {
                    $register->updateStages($space, $codes, $selection, $statuses, $independent);
                } else {
                    $register->link($this->project->id, $args['folder'], $codes, $selection, $statuses, $independent);
                }
            });
        }

        return ['stages' => $layout, 'independent_review' => $independent];
    }
}
