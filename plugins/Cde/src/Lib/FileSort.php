<?php
declare(strict_types=1);

namespace Cde\Lib;

use Cake\I18n\I18n;
use Collator;

/**
 * Ordering for the visible WIP files, independent of the export scan.
 */
final readonly class FileSort
{
    public string $key;
    public bool $descending;

    /**
     * Only accept known columns from the request query.
     */
    public function __construct(array $query)
    {
        $key = $query['sort'] ?? null;
        $this->key = in_array($key, ['name', 'date', 'size'], true) ? $key : 'name';
        $this->descending = $key === $this->key && ($query['direction'] ?? null) === 'desc';
    }

    /**
     * Keep default links short when navigating folders and previews.
     */
    public function params(): array
    {
        if ($this->key === 'name' && !$this->descending) {
            return [];
        }

        return ['sort' => $this->key, 'direction' => $this->descending ? 'desc' : 'asc'];
    }

    /**
     * Start with newest or largest first and toggle the active column.
     */
    public function next(string $key): array
    {
        $descending = $key === $this->key ? !$this->descending : $key !== 'name';

        return ['sort' => $key, 'direction' => $descending ? 'desc' : 'asc'];
    }

    /**
     * Keep folders first and use natural filename order to resolve equal dates and sizes.
     */
    public function apply(array &$items): void
    {
        $names = new Collator(I18n::getLocale());
        $names->setAttribute(Collator::NUMERIC_COLLATION, Collator::ON);
        $names->setStrength(Collator::SECONDARY);
        $direction = $this->descending ? -1 : 1;
        uasort($items, function ($a, $b) use ($names, $direction) {
            if ($a->is_folder !== $b->is_folder) {
                return $b->is_folder <=> $a->is_folder;
            }
            if (!$a->is_folder && $this->key !== 'name') {
                $order = $this->key === 'date' ? $a->mtime <=> $b->mtime : $a->size <=> $b->size;
                if ($order !== 0) {
                    return $direction * $order;
                }
            }

            $byName = $names->compare(basename($a->path), basename($b->path))
                ?: $names->compare($a->path, $b->path) ?: strcmp($a->path, $b->path);

            return $this->key === 'name' ? $direction * $byName : $byName;
        });
    }
}
