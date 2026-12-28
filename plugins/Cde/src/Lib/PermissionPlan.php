<?php
declare(strict_types=1);

namespace Cde\Lib;

use App\AppPluginsEnum;
use App\Model\Entity\User;
use Cake\ORM\Locator\LocatorAwareTrait;
use Projects\Lib\CdeRole;
use Projects\Model\Entity\Project;

/**
 * Desired SMB access only. No DSM session or NAS operations are involved.
 */
final class PermissionPlan
{
    use LocatorAwareTrait;

    /**
     * Company administrators have implicit portal access. Everyone else needs an explicit membership.
     */
    public function participants(Project $project, array $stages): array
    {
        $members = $this->fetchTable('Projects.ProjectsUsers')->find()->where(['project_id' => $project->id])
            ->all()->indexBy('user_id')->toArray();
        $filter = ['privileges <=' => 5];
        if ($members) {
            $filter['id IN'] = array_keys($members);
        }
        $users = $this->fetchTable('App.Users')->find()
            ->select(['id', 'company_id', 'name', 'username', 'active', 'privileges', 'access'])
            ->where(['company_id' => $project->owner_id, 'OR' => $filter])->orderByAsc('name')
            ->all()->indexBy('id')->toArray();
        /** @var \Cde\Model\Table\SynologyAccountsTable $accounts */
        $accounts = $this->fetchTable('Cde.SynologyAccounts');
        $links = $accounts->forProject($project->owner_id, $project->id, array_keys($users));
        $rows = [];
        foreach ($users as $id => $user) {
            if (!$user instanceof User) {
                continue;
            }
            $admin = $user->hasRole('admin');
            $member = $admin ? null : $members[$id];
            $role = $admin ? CdeRole::Administrator : CdeRole::tryFrom((string)$member?->cde_role);
            $account = $links[$id] ?? null;
            $assignment = $account->smb_assignments[0] ?? null;
            $membershipId = $member->id ?? null;
            $enabled = $assignment && $assignment->membership_id === $membershipId;
            $discipline = $role === CdeRole::Contributor ? $member?->cde_discipline : null;
            $selected = $admin ? $stages : array_intersect_key($stages, array_flip((array)$member?->cde_stages));
            $reason = $this->blocked($project, $user, $role);
            $grants = [];
            if (!$reason && $role) {
                $grants = $this->grants($project->id, $selected, $role, $discipline);
                if (!$grants) {
                    $reason = __d('cde', 'No matching stage or discipline.');
                }
            }
            $rows[$id] = compact('user', 'role', 'discipline', 'membershipId', 'account', 'enabled', 'reason') +
                ['grants' => $enabled ? $grants : []];
        }

        return $rows;
    }

    /**
     * No implicit access from a username alone.
     */
    private function blocked(Project $project, User $user, ?CdeRole $role): ?string
    {
        if (!$project->active) {
            return __d('cde', 'Inactive project.');
        }
        if (!$user->active || !$user->hasAccess(AppPluginsEnum::Projects)) {
            return __d('cde', 'Inactive user or no Projects access.');
        }
        if (!$role) {
            return __d('cde', 'No CDE role.');
        }
        if (!$role->managesFiles() && $role !== CdeRole::Contributor) {
            return __d('cde', 'This role has no WIP access.');
        }

        return null;
    }

    /**
     * List explicit targets. Never propagate a manager grant into retired discipline folders.
     */
    private function grants(string $projectId, array $stages, CdeRole $role, ?string $discipline): array
    {
        $grants = [];
        foreach ($stages as $stage) {
            if (!StageLayout::active($stage)) {
                continue;
            }
            $wip = $stage['folder'] . '/01_WIP';
            foreach ($stage['disciplines'] as $name) {
                if (!$role->managesFiles() && $discipline !== $name) {
                    continue;
                }
                // One immutable group per target. Retiring one folder cannot leave a manager
                // group with inherited rights there. Keep within the DSM CLI's 15-character limit.
                $path = $wip . '/' . $name;
                $group = 'cde_' . substr(hash('sha256', $projectId . '/' . $path), 0, 11);
                $grants[] = compact('group', 'path');
            }
        }

        return $grants;
    }
}
