<?php
declare(strict_types=1);

namespace Expenses\Lib;

use Cake\I18n\Date;
use Cake\ORM\TableRegistry;
use Expenses\Model\Entity\BookingOrder;
use Expenses\Model\Entity\FixedAsset;
use RuntimeException;

/**
 * Straight-line depreciation of fixed assets.
 *
 * Depreciation runs monthly from the first day of the month after the asset was put into use
 * until the month before disposal, and never exceeds the cost. A booking is cumulative:
 * it books the depreciation due until the end of the period minus what was already booked
 * for the asset (opening depreciation plus booking order entries linked to the asset),
 * so periods may be booked monthly, quarterly or yearly in any order.
 *
 * Booking: debit depreciation expense (43x), credit accumulated depreciation (009, 03x, 05x).
 */
class Depreciation
{
    /**
     * Booking order kind of a depreciation booking.
     */
    public const KIND_DEPRECIATION = 'depreciation';

    /**
     * Value of booking_order_entries.model for entries linked to an asset.
     */
    public const MODEL = 'FixedAsset';

    /**
     * Constructor.
     *
     * @param string $ownerId Company id.
     * @param string $userId Current user id.
     */
    public function __construct(private string $ownerId, private string $userId = '')
    {
    }

    /**
     * Period: "Y" for the whole year, otherwise as in Vat::period().
     *
     * @param int $year Year.
     * @param string $period Period.
     * @return array{from: \Cake\I18n\Date, to: \Cake\I18n\Date, label: string}
     */
    public static function period(int $year, string $period): array
    {
        if ($period === 'Y') {
            return [
                'from' => Date::create($year, 1, 1),
                'to' => Date::create($year, 12, 31),
                'label' => (string)$year,
            ];
        }

        return Vat::period($year, $period);
    }

    /**
     * Period options: year, quarters and months.
     *
     * @return array<int|string, string>
     */
    public static function periodOptions(): array
    {
        return ['Y' => __d('expenses', 'Whole year')] + Vat::periodOptions();
    }

    /**
     * Number of depreciation months of the asset until the given day (inclusive, whole months only).
     *
     * @param \Expenses\Model\Entity\FixedAsset $asset Asset.
     * @param \Cake\I18n\Date $until Last day.
     * @return int
     */
    public static function months(FixedAsset $asset, Date $until): int
    {
        $start = $asset->date_in_use->startOfMonth()->addMonths(1);
        $end = $until->addDays(1)->startOfMonth();
        if ($asset->date_disposed !== null) {
            $disposed = $asset->date_disposed->startOfMonth();
            if ($disposed->lessThan($end)) {
                $end = $disposed;
            }
        }
        if (!$start->lessThan($end)) {
            return 0;
        }

        return ((int)$end->format('Y') - (int)$start->format('Y')) * 12
            + (int)$end->format('n') - (int)$start->format('n');
    }

    /**
     * Accumulated depreciation due until the given day.
     *
     * @param \Expenses\Model\Entity\FixedAsset $asset Asset.
     * @param \Cake\I18n\Date $until Last day.
     * @return float
     */
    public static function accumulated(FixedAsset $asset, Date $until): float
    {
        $cost = (float)$asset->cost;
        $amount = round($cost * (float)$asset->rate / 100 * self::months($asset, $until) / 12, 2);

        return min($cost, $amount);
    }

    /**
     * Depreciation already booked per asset: opening depreciation plus linked entries
     * (credit minus debit) of the company's booking orders, without the given order.
     *
     * @param array<\Expenses\Model\Entity\FixedAsset> $assets Assets.
     * @param string|null $excludeOrderId Booking order to leave out.
     * @param bool $postedOnly Only posted and locked booking orders.
     * @return array<string, float>
     */
    public function booked(array $assets, ?string $excludeOrderId = null, bool $postedOnly = false): array
    {
        $result = [];
        foreach ($assets as $asset) {
            $result[$asset->id] = round((float)$asset->opening_depreciation, 2);
        }
        if (empty($result)) {
            return $result;
        }

        $Entries = TableRegistry::getTableLocator()->get('Expenses.BookingOrderEntries');
        $query = $Entries->find()->innerJoinWith('BookingOrders');
        $query
            ->select([
                'foreign_id' => 'BookingOrderEntries.foreign_id',
                'amount' => $query->func()->sum(
                    $query->expr('BookingOrderEntries.credit - BookingOrderEntries.debit'),
                ),
            ])
            ->where([
                'BookingOrders.owner_id' => $this->ownerId,
                'BookingOrderEntries.model' => self::MODEL,
                'BookingOrderEntries.foreign_id IN' => array_keys($result),
            ])
            ->groupBy(['BookingOrderEntries.foreign_id'])
            ->disableHydration();
        if ($excludeOrderId !== null) {
            $query->where(['BookingOrders.id !=' => $excludeOrderId]);
        }
        if ($postedOnly) {
            $query->where(['BookingOrders.status IN' => [BookingOrder::STATUS_POSTED, BookingOrder::STATUS_LOCKED]]);
        }
        foreach ($query->all() as $row) {
            $result[$row['foreign_id']] = round($result[$row['foreign_id']] + (float)$row['amount'], 2);
        }

        return $result;
    }

    /**
     * The company's assets in use on the given day or earlier (including disposed ones).
     *
     * @param \Cake\I18n\Date|null $until Last day, or null for all.
     * @return array<\Expenses\Model\Entity\FixedAsset>
     */
    public function assets(?Date $until = null): array
    {
        $query = TableRegistry::getTableLocator()->get('Expenses.FixedAssets')->find()
            ->contain(['Accounts'])
            ->where(['FixedAssets.owner_id' => $this->ownerId])
            ->orderBy(['FixedAssets.no' => 'ASC', 'FixedAssets.title' => 'ASC']);
        if ($until !== null) {
            $query->where(['FixedAssets.date_in_use <=' => $until]);
        }

        /** @var array<\Expenses\Model\Entity\FixedAsset> $assets */
        $assets = $query->all()->toList();

        return $assets;
    }

    /**
     * Depreciation to book per asset until the given day.
     *
     * @param \Cake\I18n\Date $until Last day.
     * @param string|null $excludeOrderId Booking order being recreated.
     * @return array<array{asset: \Expenses\Model\Entity\FixedAsset, accumulated: float, booked: float, amount: float}>
     */
    public function due(Date $until, ?string $excludeOrderId = null): array
    {
        $assets = $this->assets($until);
        $booked = $this->booked($assets, $excludeOrderId);

        $rows = [];
        foreach ($assets as $asset) {
            $accumulated = self::accumulated($asset, $until);
            $rows[] = [
                'asset' => $asset,
                'accumulated' => $accumulated,
                'booked' => $booked[$asset->id],
                'amount' => round($accumulated - $booked[$asset->id], 2),
            ];
        }

        return $rows;
    }

    /**
     * Returns the depreciation booking order dated on the given day, if any.
     *
     * @param \Cake\I18n\Date $date Booking date.
     * @return \Expenses\Model\Entity\BookingOrder|null
     */
    public function findBooking(Date $date): ?BookingOrder
    {
        /** @var \Expenses\Model\Entity\BookingOrder|null $order */
        $order = TableRegistry::getTableLocator()->get('Expenses.BookingOrders')->find()
            ->where(['owner_id' => $this->ownerId, 'kind' => self::KIND_DEPRECIATION, 'date_created' => $date])
            ->first();

        return $order;
    }

    /**
     * Creates (or recreates, while still a draft) the depreciation booking order
     * dated on the last day of the period.
     *
     * @param int $year Year.
     * @param string $period Period ("Y", "Q1".."Q4" or "1".."12").
     * @return \Expenses\Model\Entity\BookingOrder
     * @throws \RuntimeException When the booking cannot be created.
     */
    public function createBooking(int $year, string $period): BookingOrder
    {
        $range = self::period($year, $period);
        $existing = $this->findBooking($range['to']);
        if ($existing !== null && $existing->status !== BookingOrder::STATUS_DRAFT) {
            throw new RuntimeException(__d(
                'expenses',
                'The depreciation for {0} is already posted. Return it to draft first.',
                $range['label'],
            ));
        }

        $title = __d('expenses', 'Depreciation {0}', $range['label']);
        $lines = [];
        foreach ($this->due($range['to'], $existing?->id) as $row) {
            if ($row['amount'] === 0.0) {
                continue;
            }
            $asset = $row['asset'];
            $debit = $row['amount'] > 0 ? number_format($row['amount'], 2, '.', '') : '0.00';
            $credit = $row['amount'] < 0 ? number_format(-$row['amount'], 2, '.', '') : '0.00';
            $descript = mb_substr((string)$asset, 0, 255);
            $lines[] = [
                'account_id' => $asset->expense_account_id,
                'descript' => $descript,
                'debit' => $debit,
                'credit' => $credit,
            ];
            $lines[] = [
                'account_id' => $asset->correction_account_id,
                'descript' => $descript,
                'debit' => $credit,
                'credit' => $debit,
                'model' => self::MODEL,
                'foreign_id' => $asset->id,
            ];
        }
        if (empty($lines)) {
            throw new RuntimeException(__d(
                'expenses',
                'There is no depreciation to book until {0}.',
                $range['to']->format('d.m.Y'),
            ));
        }

        /** @var \Expenses\Model\Table\BookingOrdersTable $BookingOrders */
        $BookingOrders = TableRegistry::getTableLocator()->get('Expenses.BookingOrders');

        /** @var \Expenses\Model\Entity\BookingOrder $order */
        $order = $BookingOrders->getConnection()->transactional(
            function () use ($BookingOrders, $existing, $range, $title, $lines) {
                $order = $existing;
                if ($order === null) {
                    $order = $BookingOrders->newEntity([
                        'owner_id' => $this->ownerId,
                        'opener_id' => $this->userId,
                        'title' => $title,
                        'date_created' => $range['to'],
                        'status' => BookingOrder::STATUS_DRAFT,
                    ]);
                    $order->kind = self::KIND_DEPRECIATION;
                    $BookingOrders->saveOrFail($order);
                } else {
                    $BookingOrders->BookingOrderEntries->deleteAll(['booking_order_id' => $order->id]);
                }

                $entries = [];
                foreach ($lines as $i => $line) {
                    $entries[] = $BookingOrders->BookingOrderEntries->newEntity($line + [
                        'booking_order_id' => $order->id,
                        'no' => $i + 1,
                    ]);
                }
                $BookingOrders->BookingOrderEntries->saveManyOrFail($entries);

                return $order;
            },
        );

        return $order;
    }
}
