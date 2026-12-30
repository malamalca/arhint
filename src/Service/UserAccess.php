<?php
declare(strict_types=1);

namespace App\Service;

use App\AppPluginsEnum;
use App\Model\Entity\User;
use App\Model\Table\UsersTable;
use Cake\Core\Plugin;
use Cake\Datasource\EntityInterface;
use Cake\Http\Exception\NotFoundException;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\ORM\Query\SelectQuery;
use Cake\Utility\Text;
use Projects\Model\Entity\ProjectsUser;
use Projects\Model\Table\ProjectsUsersTable;

final class UserAccess
{
    use LocatorAwareTrait;

    /** The caller must authorize the target user before loading any access data. */
    public function __construct(private UsersTable $users, private User $user)
    {
    }

    /** @return array<string, string> */
    public static function modules(): array
    {
        $labels = [];
        foreach (AppPluginsEnum::cases() as $plugin) {
            $labels[$plugin->name] = match ($plugin) {
                AppPluginsEnum::Calendar => __('Calendar'),
                AppPluginsEnum::Crm => 'CRM',
                AppPluginsEnum::Documents => __('Documents'),
                AppPluginsEnum::Expenses => __('Expenses'),
                AppPluginsEnum::Projects => __('Projects'),
            };
        }

        return $labels;
    }

    /** @return array<int, string> Assignable roles. Root is retained only on existing root accounts. */
    public static function privileges(): array
    {
        return [5 => __('Admin'), 7 => __('Group Admin'), 10 => __('Editor'), 15 => __('Reader')];
    }

    /** Display the current role including legacy privilege levels. */
    public static function role(User $user): string
    {
        return $user->hasRole('root') ? __('Root') :
            (self::privileges()[$user->privileges] ?? (string)$user->privileges);
    }

    /** @return array<string, string> Effective modules or just the explicit selection for the editor. */
    public static function enabled(User $user, bool $explicit = false): array
    {
        if (!$explicit && $user->hasRole('admin')) {
            return self::modules();
        }
        $result = [];
        $labels = self::modules();
        foreach (AppPluginsEnum::cases() as $plugin) {
            if ((int)$user->access & 1 << $plugin->getOrdinal()) {
                $result[$plugin->name] = $labels[$plugin->name];
            }
        }

        return $result;
    }

    /** Apply the explicit checkboxes without changing project or counter assignments. */
    public function setModules(mixed $modules): void
    {
        $modules = $modules === '' ? [] : $modules;
        $choices = self::modules();
        if (!is_array($modules) || !array_all($modules, fn($v) => is_string($v) && isset($choices[$v]))) {
            $this->user->setError('modules', __('Invalid access selection.'));

            return;
        }

        // Preserve bits not represented by the current plugin enum.
        $access = (int)$this->user->access;
        foreach (AppPluginsEnum::cases() as $plugin) {
            $bit = 1 << $plugin->getOrdinal();
            $access = in_array($plugin->name, $modules, true) ? $access | $bit : $access & ~$bit;
        }
        $this->user->access = $access;
    }

    /** @return array<string, string> */
    public static function groups(): array
    {
        $groups = [];
        if (Plugin::isLoaded('Projects')) {
            $groups['project'] = __('Projects');
        }
        if (Plugin::isLoaded('Documents')) {
            $groups['counter'] = __('Document counters');
        }

        return $groups;
    }

    /**
     * Apply the same tenant boundary to the overview, suggestions and individual changes.
     *
     * @return \Cake\ORM\Query\SelectQuery<\Cake\Datasource\EntityInterface>
     */
    private function resources(string $kind): SelectQuery
    {
        if (!isset(self::groups()[$kind])) {
            throw new NotFoundException();
        }
        $project = $kind === 'project';
        $table = $this->fetchTable($project ? 'Projects.Projects' : 'Documents.DocumentsCounters');
        $alias = $table->getAlias();
        $join = $project ? 'projects_users' : 'documents_counters_users';

        return $table->find()
            ->select([$alias . '.id', $alias . '.title', $alias . '.active', 'link_id' => 'Link.id'])
            ->leftJoin(['Link' => $join], [
                "Link.{$kind}_id = {$alias}.id",
                'Link.user_id' => $this->user->id,
            ])
            ->where([$alias . '.owner_id' => $this->user->company_id])
            ->orderBy([$alias . '.active' => 'DESC', $alias . '.title']);
    }

    /** @return array<\Cake\Datasource\EntityInterface> */
    public function assigned(string $kind): array
    {
        $query = $this->resources($kind)->where(['Link.id IS NOT' => null]);
        if ($kind === 'project') {
            $query->select(['Projects.no', 'role' => 'Link.cde_role', 'discipline' => 'Link.cde_discipline',
                'stages' => 'Link.cde_stages']);
        }

        return $query->toArray();
    }

    /** @return list<array{id: string, label: string}> */
    public function suggestions(string $kind, string $term): array
    {
        $query = $this->resources($kind)->where(['Link.id IS' => null]);
        $like = '%' . $term . '%';
        if ($kind === 'project') {
            $query->select(['Projects.no'])->where([
                'OR' => ['Projects.no LIKE' => $like, 'Projects.title LIKE' => $like],
            ]);
        } else {
            $query->where(['DocumentsCounters.active' => true, 'DocumentsCounters.title LIKE' => $like]);
        }
        $items = [];
        foreach ($query->limit(15) as $row) {
            $items[] = ['id' => $row->id, 'label' => trim(($row->no ?? '') . ' ' . $row->title) .
                ($row->active ? '' : ' (' . __('Inactive') . ')')];
        }

        return $items;
    }

    /** Existing assignments to inactive counters may still be revoked. */
    public function resource(string $kind, string $id): EntityInterface
    {
        $query = $this->resources($kind);
        if ($kind === 'project') {
            $query->select(['Projects.no'])->where(['Projects.id' => $id]);
        } else {
            $query->where(['DocumentsCounters.id' => $id, 'OR' => [
                'DocumentsCounters.active' => true, 'Link.id IS NOT' => null,
            ]]);
        }

        return $query->firstOrFail();
    }

    /** Use the project's membership rules for CDE data. */
    public function members(): ProjectsUsersTable
    {
        /** @var \Projects\Model\Table\ProjectsUsersTable $table */
        $table = $this->fetchTable('Projects.ProjectsUsers');

        return $table;
    }

    /** Save one assignment and enable its module in the same transaction. */
    public function grant(string $kind, string $id, ?ProjectsUser $member): bool
    {
        $connection = $this->users->getConnection();

        return $connection->transactional(function () use ($kind, $id, $member, $connection) {
            $user = $this->users->find()->where(['id' => $this->user->id, 'company_id' => $this->user->company_id])
                ->epilog('FOR UPDATE')->firstOrFail();
            $target = $this->resource($kind, $id);
            if ($kind === 'project') {
                if (
                    !$member || $member->user_id !== $user->id || $member->project_id !== $id ||
                    !$this->members()->save($member)
                ) {
                    return false;
                }
                $module = AppPluginsEnum::Projects;
            } else {
                if (!$target->link_id) {
                    $connection->insert('documents_counters_users', [
                        'id' => Text::uuid(), 'counter_id' => $id, 'user_id' => $user->id,
                    ]);
                }
                $module = AppPluginsEnum::Documents;
            }
            $user->access = (int)$user->access | 1 << $module->getOrdinal();

            return (bool)$this->users->save($user);
        });
    }

    /** Leave the module available for the user's other assignments. */
    public function revoke(string $kind, string $id): void
    {
        $target = $this->resource($kind, $id);
        if (!$target->link_id) {
            throw new NotFoundException();
        }
        if ($kind === 'project') {
            $this->members()->deleteOrFail($this->members()->get($target->link_id));
        } else {
            $this->users->getConnection()->delete('documents_counters_users', [
                'user_id' => $this->user->id, 'counter_id' => $id,
            ]);
        }
    }
}
