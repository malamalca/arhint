<?php
declare(strict_types=1);

namespace Projects\Controller;

use App\AppPluginsEnum;
use App\Controller\AppController as BaseController;
use Cake\Database\Driver\Sqlite;
use Cake\Event\EventInterface;
use Cake\Http\Exception\UnauthorizedException;
use Cake\ORM\Exception\PersistenceFailedException;
use Cake\ORM\Table;

class AppController extends BaseController
{
    /**
     * beforeFilterCallback
     *
     * @param \Cake\Event\EventInterface $event Event object
     * @return void
     */
    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);

        if ($this->hasCurrentUser() && !$this->getCurrentUser()->hasAccess(AppPluginsEnum::Projects)) {
            throw new UnauthorizedException(__d('projects', 'No Access'));
        }
    }

    /**
     * Lock and authorize the complete selection before writing. A failed operation rolls back the batch.
     * The callback returns null for an unchanged row, false on failure and true on success.
     */
    protected function applyBulk(Table $table, array $ids, string $permission, callable $change): int
    {
        if (!$ids || !array_all($ids, static fn($id) => is_string($id) && $id !== '')) {
            $this->Authorization->skipAuthorization();

            return 0;
        }
        $ids = array_unique($ids);
        $connection = $table->getConnection();
        try {
            return (int)$connection->transactional(function () use ($table, $ids, $permission, $change, $connection) {
                $query = $table->find()->where(['id IN' => $ids])->orderByAsc('id');
                if (!$connection->getDriver() instanceof Sqlite) {
                    $query->epilog('FOR UPDATE');
                }
                $rows = $query->all()->toList();
                if (count($rows) !== count($ids)) {
                    $this->Authorization->skipAuthorization();

                    return false;
                }
                foreach ($rows as $row) {
                    $this->Authorization->authorize($row, $permission);
                }
                $count = 0;
                foreach ($rows as $row) {
                    $changed = $change($row);
                    if ($changed === false) {
                        return false;
                    }
                    $count += (int)$changed;
                }

                return $count;
            });
        } catch (PersistenceFailedException $exception) {
            $this->log($exception->getMessage(), 'error');

            return 0;
        }
    }
}
