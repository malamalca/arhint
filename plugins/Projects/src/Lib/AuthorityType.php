<?php
declare(strict_types=1);

namespace Projects\Lib;

use Cake\Datasource\EntityInterface;

/**
 * Types of authority procedures. The type of a case decides which events it accepts and how its state is derived.
 */
class AuthorityType
{
    public const OPINION = 'opinion';
    public const BUILDING_PERMIT = 'building_permit';
    public const USE_PERMIT = 'use_permit';

    private const OPINION_KINDS = [
        'submission', 'conditions', 'opinion', 'request', 'supplement', 'other', 'void',
    ];
    private const PERMIT_KINDS = [
        'submission', 'request', 'supplement', 'demand', 'fulfilment', 'permit', 'final', 'rejection', 'other', 'void',
    ];

    /**
     * @return array<string, string> Section titles in display order.
     */
    public static function labels(): array
    {
        return [
            self::OPINION => __d('projects', 'Conditions and opinions'),
            self::BUILDING_PERMIT => __d('projects', 'Building permit'),
            self::USE_PERMIT => __d('projects', 'Use permit'),
        ];
    }

    /**
     * @return array<string, string> Titles of the actions that add a case.
     */
    public static function addLabels(): array
    {
        return [
            self::OPINION => __d('projects', 'Add authority'),
            self::BUILDING_PERMIT => __d('projects', 'Add building permit'),
            self::USE_PERMIT => __d('projects', 'Add use permit'),
        ];
    }

    /**
     * @param \Cake\Datasource\EntityInterface $case Case.
     * @return string
     */
    public static function of(EntityInterface $case): string
    {
        return (string)($case->type ?? '') ?: self::OPINION;
    }

    /**
     * @param string $type Type.
     * @return bool A single application that ends with a permit.
     */
    public static function isPermit(string $type): bool
    {
        return $type === self::BUILDING_PERMIT || $type === self::USE_PERMIT;
    }

    /**
     * @param string $type Type.
     * @return array<string> Event kinds the procedure accepts, in the order they are offered.
     */
    public static function kinds(string $type): array
    {
        return self::isPermit($type) ? self::PERMIT_KINDS : self::OPINION_KINDS;
    }
}
