<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;
use Cake\Validation\Validator;

/**
 * OAuth clients of the MCP server (dynamic registration). A global table:
 * a client is a program and has no owner.
 *
 * @method \App\Model\Entity\McpClient newEmptyEntity()
 * @method \App\Model\Entity\McpClient get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \App\Model\Entity\McpClient saveOrFail(\Cake\Datasource\EntityInterface $entity, array $options = [])
 */
class McpClientsTable extends Table
{
    /**
     * @param array<string, mixed> $config Config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('mcp_clients');
        $this->setPrimaryKey('id');
        $this->getSchema()->setColumnType('redirect_uris', 'json');
        $this->addBehavior('Timestamp');
    }

    /**
     * @param \Cake\Validation\Validator $validator Validator.
     * @return \Cake\Validation\Validator
     */
    public function validationDefault(Validator $validator): Validator
    {
        return $validator
            ->requirePresence('name', 'create')
            ->notEmptyString('name')
            ->maxLength('name', 200)
            ->requirePresence('redirect_uris', 'create')
            ->array('redirect_uris');
    }
}
