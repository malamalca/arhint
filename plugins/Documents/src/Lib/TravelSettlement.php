<?php
declare(strict_types=1);

namespace Documents\Lib;

use Documents\Model\Entity\TravelOrder;
use Documents\Model\Entity\TravelOrdersExpense;

/**
 * Private-sector travel. Tax ceilings never reduce the employee's contractual reimbursement.
 * URED4359, arts. 4–6. Foreign amounts from Ur. l. RS 102/2025, annex to URED9393.
 */
final class TravelSettlement
{
    private const EUR_48 = [
        'Albanija', 'Andora', 'Armenija', 'Azerbajdžan', 'Belorusija', 'Bolgarija', 'Bosna in Hercegovina',
        'Ciper', 'Češka', 'Črna gora', 'Estonija', 'Grčija', 'Gruzija', 'Hrvaška', 'Kosovo', 'Latvija',
        'Litva', 'Madžarska', 'Malta', 'Moldavija', 'Poljska', 'Romunija', 'Rusija', 'San Marino',
        'Severna Makedonija', 'Slovaška', 'Srbija', 'Turčija', 'Ukrajina',
    ];
    private const EUR_66 = [
        'Avstrija', 'Danska', 'Finska', 'Francija', 'Irska', 'Islandija', 'Italija', 'Lihtenštajn',
        'Luksemburg', 'Monako', 'Nemčija', 'Nizozemska', 'Norveška', 'Portugalska', 'Španija', 'Švedska',
        'Švica', 'Vatikan', 'Združeno kraljestvo',
    ];
    private const USD = [
        'Avstralija' => 72, 'Japonska' => 120, 'Kanada' => 72, 'Kitajska' => 53, 'Kitajska (Hongkong)' => 84,
        'Kitajska (Peking, Šanghaj)' => 108, 'Nova Zelandija' => 72, 'ZDA' => 72, 'Druge države' => 60,
    ];

    /**
     * List destinations available for an allowance.
     */
    public static function destinations(): array
    {
        $names = array_keys(self::rates());
        sort($names);

        return ['Slovenija' => 'Slovenija'] + array_combine($names, $names);
    }

    /**
     * Return the full daily limits in the original currencies.
     */
    private static function rates(): array
    {
        return array_fill_keys(self::EUR_48, 48) + array_fill_keys(self::EUR_66, 66)
            + ['Belgija' => 76, 'Rusija (Moskva, Sankt Petersburg)' => 96] + self::USD;
    }

    /**
     * Map cost categories to localized names.
     */
    public static function categories(): array
    {
        return [
            'daily' => __d('documents', 'Daily allowance'),
            'lodging' => __d('documents', 'Accommodation'),
            'transport' => __d('documents', 'Passenger transport'),
            'fuel' => __d('documents', 'Fuel for company vehicle'),
            'parking' => __d('documents', 'Parking, tolls and fees'),
            'other' => __d('documents', 'Other costs for payroll review'),
        ];
    }

    /**
     * List transport modes selectable at approval.
     */
    public static function transports(): array
    {
        return [
            'private' => __d('documents', 'Private vehicle'),
            'company' => __d('documents', 'Company vehicle'),
            'public' => __d('documents', 'Public transport'),
            'air' => __d('documents', 'Air travel'),
            'taxi' => __d('documents', 'Taxi'),
            'rental' => __d('documents', 'Rental vehicle'),
            'other' => __d('documents', 'Other (specify in route description)'),
        ];
    }

    /**
     * Return the first issue preventing signature or approval.
     */
    public static function headerError(TravelOrder $order): ?string
    {
        if (
            !$order->employee_id || !$order->dat_issue || !$order->dat_task || !trim((string)$order->title)
            || !trim(strip_tags((string)$order->descript)) || !$order->departure || !$order->arrival
            || $order->arrival <= $order->departure
        ) {
            return __d('documents', 'Check traveller, issue and trip dates, purpose, route, departure and return.');
        }
        $modes = explode(',', (string)$order->transport);
        if (array_diff($modes, array_keys(self::transports()))) {
            return __d('documents', 'Specify the approved modes of transport.');
        }
        if (array_intersect($modes, ['private', 'company']) && !trim((string)$order->vehicle_registration)) {
            return __d('documents', 'Enter the vehicle registration.');
        }
        if ($order->advance < 0 || ($order->advance > 0 && !$order->dat_advance)) {
            return __d('documents', 'Check the advance and its payment date.');
        }

        return null;
    }

    /**
     * The tax ceiling changed for travel reimbursements from July 2022 (Ur. l. RS 87/2022).
     */
    public static function mileageRate(TravelOrder $order): float
    {
        $month = $order->departure?->format('Y-m') ?? $order->dat_task?->format('Y-m');

        return $month && $month < '2022-07' ? 0.37 : 0.43;
    }

    /** EUR per unit of the original currency. */
    public static function amount(TravelOrdersExpense $expense): ?float
    {
        $rate = 1.0;
        if ($expense->currency !== 'EUR') {
            if (
                !preg_match('/^[A-Z]{3}$/D', (string)$expense->currency)
                || (float)$expense->exchange_rate <= 0 || !$expense->rate_date || !trim((string)$expense->rate_source)
            ) {
                return null;
            }
            $rate = (float)$expense->exchange_rate;
        }

        return round(round((float)$expense->quantity * (float)$expense->price, 2) * $rate, 2);
    }

    /**
     * Suggest the first unclaimed period. Prices are in the destination's original currency.
     */
    public static function nextAllowance(TravelOrder $order): ?array
    {
        if (!$order->departure || !$order->arrival) {
            return null;
        }
        $used = [];
        foreach ($order->travel_orders_expenses ?? [] as $expense) {
            if ($expense->category === 'daily' && $expense->start_time) {
                $used[$expense->start_time->getTimestamp()] = true;
            }
        }
        $start = $order->departure->getTimestamp();
        while (isset($used[$start])) {
            $start += 86400;
        }
        $end = min($order->arrival->getTimestamp(), $start + 86400);
        if ($end <= $start) {
            return null;
        }
        $from = $order->departure->setTimestamp($start);
        $prices = [];
        foreach (self::destinations() as $destination) {
            if ($from->format('Y') < ($destination === 'Slovenija' ? 2023 : 2026)) {
                continue;
            }
            $prices[$destination] = [
                'currency' => isset(self::USD[$destination]) ? 'USD' : 'EUR',
                'amount' => self::allowance($end - $start, $destination, false, 1),
                'breakfast' => self::allowance($end - $start, $destination, true, 1),
            ];
        }

        return [
            'start' => $from->format('Y-m-d\TH:i'),
            'end' => $from->setTimestamp($end)->format('Y-m-d\TH:i'),
            'prices' => $prices,
        ];
    }

    /** One allowance for each successive 24h period or the final remainder. */
    public static function allowance(int $seconds, string $destination, bool $breakfast, float $usdRate = 0): ?float
    {
        $domestic = $destination === 'Slovenija';
        $base = self::rates()[$destination] ?? null;
        if (!$domestic && (!$base || (isset(self::USD[$destination]) && $usdRate <= 0))) {
            return null;
        }
        $full = $seconds > ($domestic ? 12 : 14) * 3600;
        $amount = match (true) {
            $seconds <= 6 * 3600 => 0,
            $seconds <= 8 * 3600 => $domestic ? 9.69 : $base * 0.25,
            !$full => $domestic ? 13.88 : $base * 0.75,
            default => $domestic ? 27.81 : $base,
        };
        if ($breakfast && $seconds > 8 * 3600) {
            $amount *= $full ? 0.90 : 0.85;
        }

        return round($amount * (isset(self::USD[$destination]) ? $usdRate : 1), 2);
    }

    /**
     * @return array{total: float, taxable: float, errors: array<string>}
     */
    public static function review(TravelOrder $order): array
    {
        $errors = [];
        $total = $taxable = 0;
        $modes = explode(',', (string)$order->transport);
        $start = $order->departure?->getTimestamp() ?? 0;
        $end = $order->arrival?->getTimestamp() ?? 0;
        $periods = [];
        foreach ($order->travel_orders_mileages ?? [] as $mileage) {
            if (
                !in_array('private', $modes, true) || !$mileage->start_time || !$mileage->end_time
                || $mileage->start_time < $order->departure || $mileage->end_time > $order->arrival
                || $mileage->end_time <= $mileage->start_time || !trim((string)$mileage->road_description)
                || $mileage->distance_km <= 0 || $mileage->price_per_km === null || $mileage->price_per_km < 0
            ) {
                $errors[] = __d('documents', 'Check the private vehicle approval, mileage route and times.');
            }
            $cents = (int)round($mileage->distance_km * $mileage->price_per_km * 100);
            $total += $cents;
            $taxable += max(0, $cents - (int)round($mileage->distance_km * self::mileageRate($order) * 100));
        }
        foreach ($order->travel_orders_expenses ?? [] as $expense) {
            $amount = self::amount($expense);
            if ($amount === null) {
                $errors[] = __d('documents', 'Enter the currency, exchange rate, date and source.');
                continue;
            }
            $paid = (int)round(($expense->approved_total ?? $amount) * 100);
            $total += $paid;
            if (
                !isset(self::categories()[$expense->category ?? '']) || $expense->quantity <= 0
                || $expense->price === null || $expense->price < 0 || $paid < 0 || $paid > round($amount * 100)
                || ($expense->approved_total !== null && !$expense->approved_by_id)
            ) {
                $errors[] = __d('documents', 'Review the expense category, amount and approval.');
            }
            if ($expense->category === 'daily') {
                $time = $expense->start_time?->getTimestamp() ?? 0;
                $offset = $time - $start;
                $seconds = min(86400, $end - $time);
                $destination = (string)$expense->destination;
                $rate = $expense->currency === 'USD' ? (float)$expense->exchange_rate : 0;
                $limit = self::allowance($seconds, $destination, (bool)$expense->breakfast, $rate);
                if (
                    $offset < 0 || $seconds <= 0 || $offset % 86400 !== 0 || isset($periods[$time])
                    || ($expense->end_time && $expense->end_time->getTimestamp() !== $time + $seconds)
                    || (float)$expense->quantity !== 1.0 || $limit === null
                    || $expense->start_time?->format('Y') < ($destination === 'Slovenija' ? 2023 : 2026)
                ) {
                    $errors[] = __d('documents', 'Check allowance period, destination, currency and quantity.');
                }
                $periods[$time] = true;
                $taxable += max(0, $paid - (int)round((float)$limit * 100));
            } else {
                if ($paid && !trim((string)$expense->evidence)) {
                    $errors[] = __d('documents', 'Reference the receipt or external archive for each actual expense.');
                }
                if (
                    ($expense->category === 'fuel' && !in_array('company', $modes, true))
                    || ($expense->category === 'transport'
                        && !array_intersect($modes, ['air', 'taxi', 'public', 'rental']))
                ) {
                    $errors[] = __d('documents', 'The expense does not match the approved transport.');
                }
                if ($expense->category === 'other') {
                    $taxable += $paid;
                }
            }
        }

        return ['total' => $total / 100, 'taxable' => $taxable / 100, 'errors' => array_unique($errors)];
    }
}
