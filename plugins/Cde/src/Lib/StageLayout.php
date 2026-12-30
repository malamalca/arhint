<?php
declare(strict_types=1);

namespace Cde\Lib;

use Projects\Lib\CdeRole;

/**
 * Stage layouts are stored in cde_spaces.stages. The original format mapped codes to folder names.
 */
final class StageLayout
{
    /**
     * Legacy stages are active until their lifecycle is explicitly changed.
     */
    public static function statuses(): array
    {
        return [
            'planned' => __d('cde', 'Planned'), 'active' => __d('cde', 'Active'),
            'hold' => __d('cde', 'On hold'), 'completed' => __d('cde', 'Completed'),
        ];
    }

    /**
     * All states remain readable, but only active stages accept changes.
     */
    public static function active(array $layout): bool
    {
        return ($layout['status'] ?? 'active') === 'active';
    }

    /**
     * @return array<string, array{folder: string, disciplines: list<string>, excluded?: list<string>, exports?: list<string>, status?: string, managed?: list<string>}>
     */
    public static function read(array $stored): array
    {
        $all = CdeRole::disciplines();
        $result = [];
        foreach ($stored as $code => $stage) {
            $folder = is_string($stage) ? $stage : $stage['folder'];
            if (!Location::validName($folder)) {
                throw new StorageException(__d('cde', 'Invalid stage directory.'));
            }
            $values = is_string($stage) ? $all : $stage['disciplines'];
            if (!array_all($values, CdeRole::validDiscipline(...))) {
                throw new StorageException(__d('cde', 'Check the discipline selection for each stage.'));
            }
            $result[$code] = ['folder' => $folder, 'disciplines' => $values];
            if (is_array($stage) && !self::active($stage)) {
                $result[$code]['status'] = $stage['status'];
            }
            if (is_array($stage) && !empty($stage['excluded'])) {
                $result[$code]['excluded'] = $stage['excluded'];
            }
            if (is_array($stage) && isset($stage['exports'])) {
                $result[$code]['exports'] = $stage['exports'];
            }
            if (isset($stage['managed'])) {
                $result[$code]['managed'] = $stage['managed'];
            }
        }

        return $result;
    }

    /**
     * Accept a code entered directly in the setup form, even without JavaScript.
     */
    public static function withAdditional(array $codes, array $selection, array $additional): array
    {
        foreach ($additional as $stage => $value) {
            if ($value === null || $value === '' || ($codes[$stage] ?? '0') === '0') {
                continue;
            }
            $code = is_string($value) ? strtoupper(trim($value)) : '';
            if (!CdeRole::validDiscipline($code)) {
                throw new StorageException(__d('cde', 'Enter a valid discipline code.'));
            }
            if (($selection[$stage] ?? '') === '') {
                $selection[$stage] = [];
            }
            if (!is_array($selection[$stage])) {
                throw new StorageException(__d('cde', 'Check the discipline selection for each stage.'));
            }
            $selection[$stage][] = $code;
        }

        return $selection;
    }

    /**
     * Keep existing stage directories, even if the global template changes. An empty set
     * is valid for a consolidated stage without discipline-specific plans.
     */
    public static function select(array $existing, array $codes, ?array $selection, array $statuses = []): array
    {
        $templates = CdeRole::stages();
        $enabled = $existing;
        foreach ($codes as $key => $code) {
            // Only an explicit unchecked stage can remove an existing stage.
            if ($code === '0') {
                unset($enabled[$key]);
                continue;
            }
            if (!is_string($code) || (!isset($templates[$code]) && !isset($existing[$code]))) {
                throw new StorageException(__d('cde', 'Invalid stage directory.'));
            }
            $enabled[$code] = true;
        }
        $all = CdeRole::disciplines();
        $result = [];
        $used = [];
        $ordered = array_intersect_key($templates + $existing, $enabled);
        foreach (array_keys($ordered) as $code) {
            $folder = $existing[$code]['folder'] ?? $templates[$code];
            if (!Location::validName($folder) || isset($used[mb_strtolower($folder)])) {
                throw new StorageException(__d('cde', 'Invalid stage directory.'));
            }
            $used[mb_strtolower($folder)] = true;
            $values = $selection === null ? ($existing[$code]['disciplines'] ?? $all) : ($selection[$code] ?? null);
            if ($values === '') {
                $values = [];
            }
            if (!is_array($values) || !array_all($values, CdeRole::validDiscipline(...))) {
                throw new StorageException(__d('cde', 'Check the discipline selection for each stage.'));
            }
            $result[$code] = ['folder' => $folder, 'disciplines' => array_values(array_unique($values))];
            $status = $statuses[$code] ?? $existing[$code]['status'] ?? 'active';
            if (!is_string($status) || !isset(self::statuses()[$status])) {
                throw new StorageException(__d('cde', 'Invalid stage status.'));
            }
            if ($status !== 'active') {
                $result[$code]['status'] = $status;
            }
            // A disabled custom discipline can still have files. Do not treat it as an unrelated WIP folder.
            $excluded = array_diff(CdeRole::disciplines([$existing[$code] ?? null]), $all, $values);
            if ($excluded) {
                $result[$code]['excluded'] = array_values($excluded);
            }
            // Only pre-upgrade stages lack this key. An empty list means no exports.
            if (!isset($existing[$code]) || isset($existing[$code]['exports'])) {
                $result[$code]['exports'] = $existing[$code]['exports'] ?? [];
            }
            if (isset($existing[$code]['managed'])) {
                $result[$code]['managed'] = $existing[$code]['managed'];
            }
        }
        if (!$result && !$existing) {
            throw new StorageException(__d('cde', 'Choose an available folder and at least one stage.'));
        }

        return $result;
    }

    /**
     * Resolve legacy names until the first scan records the folders that actually exist.
     */
    public static function exportFolders(array $stage): array
    {
        $folders = $stage['exports'] ?? null;
        if ($folders === null) {
            $folders = [];
            foreach (['', ...$stage['disciplines']] as $discipline) {
                foreach (['05_EXPORT', 'EXPORT'] as $name) {
                    $folders[] = ltrim($discipline . '/' . $name, '/');
                }
            }
        }

        return array_values(array_filter(
            $folders,
            static fn($path) => is_string($path) && Location::validPath($path) && self::allows($stage, $path, true),
        ));
    }

    /**
     * Only the first WIP directory identifies a discipline. Keep unrelated folders and loose files.
     */
    public static function allows(array $stage, string $path, bool $isFolder): bool
    {
        if (!$isFolder && !str_contains($path, '/')) {
            return true;
        }
        $top = strtoupper(explode('/', $path, 2)[0]);

        return !in_array($top, CdeRole::disciplines([$stage]), true) || in_array($top, $stage['disciplines'], true);
    }
}
