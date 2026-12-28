<?php
declare(strict_types=1);

namespace Projects\Lib;

use Cake\Core\Configure;

enum CdeRole: string
{
    case Administrator = 'administrator';
    case Manager = 'manager';
    case Contributor = 'contributor';
    case Reviewer = 'reviewer';
    case Viewer = 'viewer';

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            self::Administrator->value => __d('projects', 'CDE administrator'),
            self::Manager->value => __d('projects', 'Project manager / coordinator'),
            self::Contributor->value => __d('projects', 'Contributor'),
            self::Reviewer->value => __d('projects', 'Reviewer / sharing approval'),
            self::Viewer->value => __d('projects', 'Site user / viewer'),
        ];
    }

    /**
     * @return list<string>
     */
    public static function disciplines(array $stages = []): array
    {
        $codes = (array)Configure::read('Cde.disciplines', ['ARC', 'STR', 'MEC', 'ELE']);
        foreach ($stages as $stage) {
            if (is_array($stage)) {
                $codes = array_merge($codes, $stage['disciplines'], $stage['excluded'] ?? []);
            }
        }

        return array_values(array_unique(array_filter($codes, self::validDiscipline(...))));
    }

    /**
     * A discipline code is also a single directory name on SMB.
     */
    public static function validDiscipline(mixed $code): bool
    {
        return is_string($code) && (bool)preg_match('/^[A-Z][A-Z0-9_-]{0,23}$/D', $code) &&
            !preg_match('/^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])$/D', $code);
    }

    /**
     * @return array<string, string> Stage code to File Station directory.
     */
    public static function stages(): array
    {
        return (array)Configure::read('Cde.stages', [
            'DPP' => '01_DPP',
            'DGD' => '02_DGD',
            'PZI' => '03_PZI',
            'PID' => '05_PID',
            'IDZ' => '00_IDZ',
            'IDP' => '01_IDP',
            'PZR' => '02_PZR',
        ]);
    }

    /**
     * Whether this role can manage all disciplines in assigned stages.
     */
    public function managesFiles(): bool
    {
        return $this === self::Administrator || $this === self::Manager;
    }
}
