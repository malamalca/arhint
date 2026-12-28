<?php
declare(strict_types=1);

namespace Cde\Lib;

use Cake\Core\Configure;
use Cake\Datasource\EntityInterface;
use Cake\Utility\Text;

final readonly class Location
{
    public string $root;

    /**
     * Resolve the shared folder assigned to this company.
     */
    public function __construct(string $companyId)
    {
        $root = Configure::read('Cde.roots.' . $companyId);
        $path = is_string($root) ? trim($root, '/') : '';
        if (!self::validPath($path)) {
            throw new StorageException(__d('cde', 'Configure a File Station shared folder for this company.'));
        }
        $this->root = '/' . $path;
    }

    /**
     * Keep project numbers readable and reserve one NAS path component for the full name.
     */
    public static function projectSlug(string $number, string $title): string
    {
        $name = preg_replace('/[^\p{L}\p{M}\p{N}_-]+/u', '_', $number . '_' . $title);
        $ascii = Text::transliterate((string)$name, 'Any-Latin; Latin-ASCII');
        $slug = trim((string)preg_replace('/[^a-zA-Z0-9-]+/', '_', $ascii), '_');
        $slug = rtrim(substr($slug, 0, 255), '_');
        if (!preg_match('/[a-zA-Z0-9]/', $slug)) {
            throw new StorageException(__d('cde', 'Check the project number and title.'));
        }

        return $slug;
    }

    /**
     * Allow one visible path component and exclude NAS system entries.
     */
    public static function validName(string $name): bool
    {
        return $name !== '' && $name === trim($name) && !str_ends_with($name, '.') &&
            !str_starts_with($name, '.') && !str_starts_with($name, '#') &&
            !str_starts_with($name, '@') && !str_starts_with($name, '~') &&
            strlen($name) <= 255 && !preg_match('/[\x00-\x1f\x7f"<>:|?*\/\\\\]/', $name);
    }

    /**
     * Check each component of a relative path.
     */
    public static function validPath(string $path): bool
    {
        return array_all(explode('/', $path), self::validName(...));
    }

    /**
     * Prevent two projects from linking the same File Station directory.
     */
    public function key(string $folder): string
    {
        $server = FileStation::baseUrl();

        return hash('sha256', mb_strtolower($server . $this->root . '/' . $folder));
    }

    /**
     * Refuse to redirect an existing register to a new share after a configuration change.
     */
    public function project(EntityInterface $space): string
    {
        if (!self::validName($space->folder) || $space->location_key !== $this->key($space->folder)) {
            throw new StorageException(__d('cde', 'Check the project folder configuration.'));
        }

        return $this->root . '/' . $space->folder;
    }
}
