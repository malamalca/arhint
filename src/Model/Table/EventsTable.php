<?php
declare(strict_types=1);

namespace App\Model\Table;

use App\Model\Entity\Event as CalendarEvent;
use ArrayObject;
use Cake\Event\Event;
use Cake\I18n\Date;
use Cake\ORM\RulesChecker;
use Cake\ORM\Table;
use Cake\Validation\Validator;

/**
 * Events Model
 *
 * @extends \Cake\ORM\Table<array{}, \App\Model\Entity\Event>
 * @property \App\Model\Table\UsersTable&\Cake\ORM\Association\BelongsTo $Users
 * @method \App\Model\Entity\Event newEmptyEntity()
 * @method \App\Model\Entity\Event newEntity(array $data, array $options = [])
 * @method \App\Model\Entity\Event[] newEntities(array $data, array $options = [])
 * @method \App\Model\Entity\Event get(mixed $primaryKey, array|string $finder = 'all', \Psr\SimpleCache\CacheInterface|string|null $cache = null, \Closure|string|null $cacheKey = null, mixed ...$args)
 * @method \App\Model\Entity\Event findOrCreate($search, callable|array|null $callback = null, $options = [])
 * @method \App\Model\Entity\Event patchEntity(\Cake\Datasource\EntityInterface $entity, array $data, array $options = [])
 * @method \App\Model\Entity\Event[] patchEntities(iterable $entities, array $data, array $options = [])
 * @method \App\Model\Entity\Event|false save(\Cake\Datasource\EntityInterface $entity, $options = [])
 * @method \App\Model\Entity\Event saveOrFail(\Cake\Datasource\EntityInterface $entity, $options = [])
 * @method \App\Model\Entity\Event[]|\Cake\Datasource\ResultSetInterface|false saveMany(iterable $entities, $options = [])
 * @method \App\Model\Entity\Event[]|\Cake\Datasource\ResultSetInterface saveManyOrFail(iterable $entities, $options = [])
 * @method \App\Model\Entity\Event[]|\Cake\Datasource\ResultSetInterface|false deleteMany(iterable $entities, $options = [])
 * @method \App\Model\Entity\Event[]|\Cake\Datasource\ResultSetInterface deleteManyOrFail(iterable $entities, $options = [])
 * @mixin \Cake\ORM\Behavior\TimestampBehavior
 */
class EventsTable extends Table
{
    /**
     * Refresh project deadlines before a synchronization snapshot.
     *
     * @param string $userId Calendar owner.
     * @return void
     */
    public function refreshCalendar(string $userId): void
    {
        $this->dispatchEvent('Calendar.Events.beforeRead', ['userId' => $userId]);
    }

    /**
     * Sync adapters assign typed values directly, bypassing form validation.
     *
     * @param \App\Model\Entity\Event $event Incoming calendar event.
     * @return bool
     */
    public function validSyncEvent(CalendarEvent $event): bool
    {
        return $event->dat_start !== null && $event->dat_end !== null &&
            $event->dat_end >= $event->dat_start &&
            mb_strlen((string)$event->title) <= 200 && mb_strlen((string)$event->location) <= 200 &&
            strlen((string)$event->body) <= 65535 && ($event->reminder === null || $event->reminder >= 0);
    }

    /**
     * Initialize method
     *
     * @param array<string, mixed> $config List of options for this table.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('events');
        $this->setDisplayField('title');
        $this->setPrimaryKey('id');

        $this->addBehavior('Timestamp');

        $this->belongsTo('Users', [
            'foreignKey' => 'calendar_id',
            'className' => 'Users',
        ]);
    }

    /**
     * Default validation rules.
     *
     * @param \Cake\Validation\Validator $validator Validator instance.
     * @return \Cake\Validation\Validator
     */
    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->uuid('id')
            ->allowEmptyString('id', null, 'create');

        $validator
            ->scalar('title')
            ->maxLength('title', 200)
            ->notEmptyString('title');

        $validator
            ->scalar('location')
            ->maxLength('location', 200)
            ->allowEmptyString('location');

        $validator
            ->scalar('body')
            ->allowEmptyString('body');

        $validator
            ->boolean('all_day')
            ->notEmptyString('all_day');

        $validator
            ->dateTime('dat_start')
            ->notEmptyDate('dat_start');

        $validator
            ->dateTime('dat_end')
            ->notEmptyDate('dat_end');

        $validator
            ->integer('reminder')
            ->allowEmptyString('reminder');

        return $validator;
    }

    /**
     * Returns a rules checker object that will be used for validating
     * application integrity.
     *
     * @param \Cake\ORM\RulesChecker $rules The rules object to be modified.
     * @return \Cake\ORM\RulesChecker
     */
    public function buildRules(RulesChecker $rules): RulesChecker
    {
        //$rules->add($rules->existsIn('user_id', 'Users'), ['errorField' => 'user_id']);

        return $rules;
    }

    /**
     * beforeMarshal method
     *
     * @param \Cake\Event\Event $event Event object.
     * @param \ArrayObject $data Post data.
     * @param \ArrayObject $options Array object.
     * @return void
     */
    public function beforeMarshal(Event $event, ArrayObject $data, ArrayObject $options): void
    {
        if (empty($data['all_day'])) {
            return;
        }

        if (!empty($data['dat_start']) && !str_contains($data['dat_start'], ' ')) {
            $data['dat_start'] .= ' 00:00:00';
        }

        if (!empty($data['dat_end']) && !str_contains($data['dat_end'], ' ')) {
            $data['dat_end'] .= ' 00:00:00';
        }
    }

    /**
     * Checks if entity belongs to user.
     *
     * @param string $entityId Entity Id.
     * @param string $ownerId User Id.
     * @return bool
     */
    public function isOwnedBy(string $entityId, string $ownerId): bool
    {
        return $this->exists(['id' => $entityId, 'calendar_id' => $ownerId]);
    }

    /**
     * Filters events by query string
     *
     * @param array<string, mixed> $filter Filter array.
     * @return array<string, mixed>
     */
    public function filter(array &$filter): array
    {
        $ret = [];

        if (!empty($filter['calendar'])) {
            $ret['conditions']['Events.calendar_id'] = $filter['calendar'];
        }

        if (!empty($filter['from'])) {
            $startDate = Date::parseDate($filter['from'], 'yyyy-MM-dd') ?? (new Date())->startOfMonth();
        } elseif (!empty($filter['month'])) {
            $startDate = Date::parseDate($filter['month'] . '-01', 'yyyy-MM-dd');
            if (!$startDate) {
                $startDate = (new Date())->startOfMonth();
            }
        } else {
            $startDate = (new Date())->startOfMonth();
        }

        if (!empty($filter['to'])) {
            $endDate = Date::parseDate($filter['to'], 'yyyy-MM-dd') ?? $startDate->endOfMonth();
            $endDate = $endDate->addDays(1);
        } else {
            $endDate = $startDate->endOfMonth()->addDays(1);
        }

        $ret['conditions']['AND'] = [
            'Events.dat_start <' => $endDate,
            'OR' => [
                'Events.dat_end >' => $startDate,
                'AND' => ['Events.all_day' => true, 'Events.dat_end >=' => $startDate],
            ],
        ];

        if (isset($filter['kind']) && $filter['kind'] != 'public') {
            unset($filter['kind']);
        }

        return $ret;
    }
}
