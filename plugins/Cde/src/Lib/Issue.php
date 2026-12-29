<?php
declare(strict_types=1);

namespace Cde\Lib;

use Cake\Datasource\EntityInterface;

/**
 * Purpose is chosen on submission. Permitted use is granted only by the release action.
 */
final class Issue
{
    /**
     * @return array<string, string>
     */
    public static function options(string $stage): array
    {
        return [
            'coordination' => __d('cde', 'Coordination'),
            'review' => __d('cde', 'Design review'),
            'reference' => __d('cde', 'Reference only'),
        ] + match ($stage) {
            'DPP' => ['conditions' => __d('cde', 'Project conditions')],
            'DGD' => ['permit' => __d('cde', 'Opinions and building permit')],
            'PZI' => [
                'tender' => __d('cde', 'Tender'),
                'construction' => __d('cde', 'Construction'),
            ],
            'PZR' => ['tender' => __d('cde', 'Tender')],
            'PID' => [
                'as_built' => __d('cde', 'As-built verification'),
                'occupancy' => __d('cde', 'Occupancy permit'),
                'handover' => __d('cde', 'Handover'),
            ],
            default => [],
        };
    }

    /**
     * Reject unknown codes and cross-stage purposes even on direct requests.
     */
    public static function code(string $stage, string $value): string
    {
        $code = strtolower(trim($value));
        if (!isset(self::options($stage)[$code])) {
            throw new StorageException(__d('cde', 'Choose an issue purpose valid for this stage.'));
        }

        return $code;
    }

    /**
     * Free text on older submissions carries no construction grant.
     */
    public static function purpose(EntityInterface $revision): string
    {
        return self::options($revision->document->stage)[$revision->purpose_code ?? ''] ?? $revision->purpose;
    }

    /**
     * Sharing permits coordination. Publication requires an explicit grant for construction.
     */
    public static function grant(EntityInterface $revision, string $state, bool $confirmed): string
    {
        if ($state === 'shared') {
            return 'coordination';
        }
        if (!$revision->purpose_code) {
            return 'legacy';
        }
        $code = self::code($revision->document->stage, $revision->purpose_code);
        if ($code === 'construction' && !$confirmed) {
            throw new StorageException(__d('cde', 'Confirm authorization for construction.'));
        }

        return $code;
    }

    /**
     * A submitted purpose, legacy string or old publication alone is never sufficient.
     */
    public static function construction(EntityInterface $revision): bool
    {
        return self::issuedForConstruction($revision) && $revision->document->published === $revision->number;
    }

    /**
     * Previously issued drawings may be checked by QR even after replacement.
     */
    public static function issuedForConstruction(EntityInterface $revision): bool
    {
        $doc = $revision->document;

        return $doc->stage === 'PZI' && $revision->purpose_code === 'construction' &&
            $revision->suitability === 'construction' && $revision->published_at &&
            $revision->published_by && !$revision->review_result;
    }

    /**
     * Describe current use independently of historical authorizations.
     */
    public static function usage(EntityInterface $revision): string
    {
        $doc = $revision->document;
        if ($doc->published === $revision->number) {
            if (self::construction($revision)) {
                return __d('cde', 'Authorized for construction');
            }
            $use = self::options($doc->stage)[$revision->suitability ?? ''] ?? null;

            return $use && $revision->suitability !== 'construction'
                ? __d('cde', '{0} only. Not for construction.', $use)
                : __d('cde', 'Legacy issue. Not for construction.');
        }
        if ($doc->shared === $revision->number) {
            return __d('cde', 'Coordination only. Not for construction.');
        }

        return __d('cde', 'No current authorization for use.');
    }
}
