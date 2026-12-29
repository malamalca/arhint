<?php
declare(strict_types=1);

namespace Cde\Lib;

use Cake\Datasource\EntityInterface;

/**
 * Human-readable labels can change independently of the registered UUID and the SMB filename.
 */
final class DocumentMetadata
{
    /**
     * @return array<string, string>
     */
    public static function types(): array
    {
        return [
            'drawing' => __d('cde', 'Drawing'),
            'model' => __d('cde', 'Model'),
            'report' => __d('cde', 'Report'),
            'calculation' => __d('cde', 'Calculation'),
            'specification' => __d('cde', 'Specification'),
            'schedule' => __d('cde', 'Schedule'),
            'permit' => __d('cde', 'Permit or opinion'),
            'other' => __d('cde', 'Other'),
        ];
    }

    /**
     * The current WIP directory remains the single authority for discipline and access.
     */
    public static function discipline(string $path, array $stage): string
    {
        $first = explode('/', $path, 2)[0];

        return str_contains($path, '/') && in_array($first, $stage['disciplines'], true) ? $first : '';
    }

    /**
     * Safe defaults also cover registrations made before the metadata migration.
     */
    public static function defaults(string $path): array
    {
        $stem = pathinfo($path, PATHINFO_FILENAME);
        $type = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'ifc', 'ifczip', 'pln', 'rvt' => 'model',
            'dwg', 'dxf' => 'drawing',
            default => 'other',
        };

        return [
            'document_no' => mb_substr($stem, 0, 100), 'title' => '', 'document_type' => $type,
            'location' => '', 'responsible_id' => null, 'source_document_id' => null, 'reference_revision_id' => null,
        ];
    }

    /**
     * Capture exactly the fields that belong to a submission. Do not copy mutable state pointers.
     */
    public static function current(EntityInterface $doc): array
    {
        $values = self::defaults($doc->path);
        foreach ($values as $key => $default) {
            $values[$key] = $doc->get($key) ?? $default;
        }

        return self::withoutDuplicateTitle($values);
    }

    /**
     * Never display later draft edits to readers of an earlier release.
     */
    public static function submitted(EntityInterface $revision): array
    {
        return self::withoutDuplicateTitle($revision->document_metadata ?? self::defaults($revision->storage_path));
    }

    /**
     * Keep a repeated document number out of the optional title.
     */
    private static function withoutDuplicateTitle(array $metadata): array
    {
        if (($metadata['title'] ?? null) === null || $metadata['title'] === $metadata['document_no']) {
            $metadata['title'] = '';
        }

        return $metadata;
    }

    /**
     * Format the visible document number and optional title.
     */
    public static function label(array $metadata): string
    {
        return $metadata['document_no'] . ($metadata['title'] === '' ? '' : ' · ' . $metadata['title']);
    }

    /**
     * Validate only editable fields. All selectable IDs come from permission-filtered lists.
     */
    public static function validate(
        array $data,
        array $people,
        array $sources,
        array $references,
        array $current = [],
    ): array {
        $result = [];
        foreach (['document_no' => 100, 'title' => 255, 'location' => 255] as $field => $limit) {
            $value = $data[$field] ?? '';
            if (!is_string($value) || mb_strlen(trim($value)) > $limit || preg_match('/[\x00-\x1f\x7f]/', $value)) {
                throw new StorageException(__d('cde', 'Check the document number, title and location.'));
            }
            $result[$field] = trim($value);
        }
        if ($result['document_no'] === '') {
            throw new StorageException(__d('cde', 'Enter a document number.'));
        }
        $type = $data['document_type'] ?? '';
        if (!is_string($type) || !isset(self::types()[$type])) {
            throw new StorageException(__d('cde', 'Choose a document type.'));
        }
        $result['document_type'] = $type;
        $choices = [
            'responsible_id' => $people,
            'source_document_id' => $sources,
            'reference_revision_id' => $references,
        ];
        foreach ($choices as $field => $options) {
            if (!array_key_exists($field, $data)) {
                continue;
            }
            $id = $data[$field];
            if (!is_string($id) || ($id !== '' && $id !== ($current[$field] ?? null) && !isset($options[$id]))) {
                throw new StorageException(__d('cde', 'Check the responsible designer, source and reference.'));
            }
            $result[$field] = $id === '' ? null : $id;
        }

        return self::withoutDuplicateTitle($result);
    }
}
