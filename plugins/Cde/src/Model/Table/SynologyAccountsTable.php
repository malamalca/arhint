<?php
declare(strict_types=1);

namespace Cde\Model\Table;

use App\Model\Entity\User;
use Cake\Core\Configure;
use Cake\Database\Exception\DatabaseException;
use Cake\ORM\Table;
use Cde\Lib\FileStation;
use Cde\Lib\StorageException;
use PDOException;

class SynologyAccountsTable extends Table
{
    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('cde_synology_accounts');
        $this->hasMany('SmbAssignments', ['className' => 'Cde.SmbAssignments', 'foreignKey' => 'account_id']);
    }

    /**
     * Only return links for the configured NAS and the current company's project participants.
     */
    public function forProject(string $companyId, string $projectId, array $userIds): array
    {
        if (!$userIds) {
            return [];
        }

        return $this->find()->where([
            'server_key' => $this->serverKey(), 'company_id' => $companyId, 'user_id IN' => $userIds,
        ])->contain(['SmbAssignments' => fn($query) => $query->where(['project_id' => $projectId])])
            ->all()->indexBy('user_id')->toArray();
    }

    /**
     * A local DSM username is an identifier, never a path, domain login or service credential.
     */
    private function usernameKey(string $username): string
    {
        $name = mb_strtolower($username);
        if (
            !preg_match('/^[\p{L}\p{N}_][\p{L}\p{M}\p{N}_.@ -]*$/uD', $username) ||
            strlen($username) > 64 || str_ends_with($username, '.') ||
            in_array($name, ['admin', 'guest', 'root', mb_strtolower((string)Configure::read('Cde.account'))], true)
        ) {
            throw new StorageException(__d('cde', 'Enter a personal Synology username.'));
        }

        return hash('sha256', $name);
    }

    /**
     * Distinct DSM servers may have unrelated users with identical names.
     */
    private function serverKey(): string
    {
        return hash('sha256', mb_strtolower(FileStation::baseUrl()));
    }

    /**
     * Links are immutable. Unlinking also clears all project choices for that identity.
     * Each project opt-in is tied to the current membership (null for company administrators).
     */
    public function saveChoice(User $user, string $projectId, ?string $membershipId, array $data): void
    {
        $conditions = [
            'company_id' => $user->company_id, 'user_id' => $user->id, 'server_key' => $this->serverKey(),
        ];
        try {
            $connection = $this->getConnection();
            $connection->transactional(function () use ($conditions, $projectId, $membershipId, $data): void {
                $account = $this->find()->where($conditions)->epilog('FOR UPDATE')->first();
                if (($account->id ?? '') !== ($data['account_id'] ?? '')) {
                    throw new StorageException(__d('cde', 'Project settings changed. Reload and try again.'));
                }
                if (($data['unlink'] ?? '') === '1') {
                    if ($account) {
                        $this->deleteOrFail($account);
                    }

                    return;
                }
                if (!$account) {
                    $name = is_string($data['username'] ?? null) ? trim($data['username']) : '';
                    $fields = $conditions + ['username' => $name, 'username_key' => $this->usernameKey($name)];
                    $key = ['server_key' => $fields['server_key'], 'username_key' => $fields['username_key']];
                    if ($this->exists($key)) {
                        throw new StorageException(__d('cde', 'This Synology username is already linked.'));
                    }
                    $account = $this->saveOrFail($this->newEntity($fields));
                }
                $assignments = $this->getAssociation('SmbAssignments')->getTarget();
                $key = ['account_id' => $account->id, 'project_id' => $projectId];
                $assignments->deleteAll($key);
                if (($data['enabled'] ?? '') === '1') {
                    $assignments->saveOrFail($assignments->newEntity($key + ['membership_id' => $membershipId]));
                }
            });
        } catch (DatabaseException | PDOException $e) {
            throw new StorageException(__d('cde', 'Could not save this link. Reload and try again.'), 0, $e);
        }
    }
}
