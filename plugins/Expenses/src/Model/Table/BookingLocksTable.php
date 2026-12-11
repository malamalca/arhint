<?php
declare(strict_types=1);

namespace Expenses\Model\Table;

use Cake\Chronos\ChronosDate;
use Cake\I18n\Date;
use Cake\ORM\Table;
use Cake\Validation\Validator;
use DateTimeInterface;
use Expenses\Model\Entity\BookingLock;

/**
 * BookingLocks Model: one row per company with the date until which the ledger is locked.
 *
 * @method \Expenses\Model\Entity\BookingLock newEmptyEntity()
 * @method \Expenses\Model\Entity\BookingLock patchEntity(\Cake\Datasource\EntityInterface $entity, array $data, array $options = [])
 */
class BookingLocksTable extends Table
{
    /**
     * Locked-until dates already read in this request, per company.
     *
     * @var array<string, \Cake\I18n\Date|null>
     */
    private array $cache = [];

    /**
     * @param array<string, mixed> $config Config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('booking_locks');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');
    }

    /**
     * @param \Cake\Validation\Validator $validator Validator.
     * @return \Cake\Validation\Validator
     */
    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->date('locked_until')
            ->allowEmptyDate('locked_until');

        return $validator;
    }

    /**
     * Returns the lock row of the company, creating an empty one when missing.
     *
     * @param string $ownerId Company id.
     * @return \Expenses\Model\Entity\BookingLock
     */
    public function forOwner(string $ownerId): BookingLock
    {
        /** @var \Expenses\Model\Entity\BookingLock|null $lock */
        $lock = $this->find()->where(['owner_id' => $ownerId])->first();
        if ($lock === null) {
            $lock = $this->newEmptyEntity();
            $lock->owner_id = $ownerId;
        }

        return $lock;
    }

    /**
     * Date until which the company's ledger is locked, or null.
     *
     * @param string $ownerId Company id.
     * @return \Cake\I18n\Date|null
     */
    public function lockedUntil(string $ownerId): ?Date
    {
        if (!array_key_exists($ownerId, $this->cache)) {
            $row = $this->find()
                ->select(['locked_until'])
                ->where(['owner_id' => $ownerId])
                ->first();
            $this->cache[$ownerId] = $row?->get('locked_until');
        }

        return $this->cache[$ownerId];
    }

    /**
     * Returns true when the date falls into the locked period of the company.
     *
     * @param string $ownerId Company id.
     * @param mixed $date Date (Date, DateTimeInterface or yyyy-mm-dd string).
     * @return bool
     */
    public function isLocked(string $ownerId, mixed $date): bool
    {
        $lockedUntil = $this->lockedUntil($ownerId);
        if ($lockedUntil === null || empty($date)) {
            return false;
        }
        $day = $date instanceof DateTimeInterface || $date instanceof ChronosDate
            ? $date->format('Y-m-d')
            : substr((string)$date, 0, 10);

        return $day <= $lockedUntil->format('Y-m-d');
    }

    /**
     * Forgets cached lock dates (after the lock was changed).
     *
     * @return void
     */
    public function clearCache(): void
    {
        $this->cache = [];
    }
}
