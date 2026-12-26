<?php
declare(strict_types=1);

namespace Crm\Model\Table;

use App\Model\Table\AttachmentsTable;
use ArrayObject;
use Cake\Datasource\EntityInterface;
use Cake\Event\EventInterface;
use Cake\ORM\TableRegistry;
use Crm\Lib\PendingUpload;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;

trait AdremaFilesTrait
{
    /** File inputs are empty on ordinary edits. Only replace their stored IDs after a successful upload. */
    public function beforeSave(EventInterface $event, EntityInterface $entity, ArrayObject $options): void
    {
        if (!$entity->isDirty('data') || !is_array($entity->data)) {
            return;
        }

        $values = $entity->user_data ?? [];
        foreach ($entity->data as $field => $value) {
            if (in_array($field, ['atch', 'xls'], true)) {
                if (
                    $value instanceof UploadedFileInterface &&
                    !in_array($value->getError(), [UPLOAD_ERR_OK, UPLOAD_ERR_NO_FILE], true)
                ) {
                    $entity->setError('data', __d('crm', 'File upload failed.'));

                    $event->setResult(false);
                    $event->stopPropagation();

                    return;
                }
            } elseif (!$value instanceof UploadedFileInterface) {
                $values[$field] = $value;
            }
        }
        $entity->set(self::DATA_COLUMN, json_encode($values, JSON_THROW_ON_ERROR));
    }

    /**
     * Stores uploaded files as attachments and replaces the previous ones.
     *
     * @param \Cake\Event\EventInterface $event Event object.
     * @param \Cake\Datasource\EntityInterface $entity Entity object.
     * @param \ArrayObject $options Options array.
     * @return void
     */
    public function afterSave(EventInterface $event, EntityInterface $entity, ArrayObject $options): void
    {
        if (!$entity->isDirty('data') || !is_array($entity->data)) {
            return;
        }
        $attachments = TableRegistry::getTableLocator()->get('App.Attachments');
        if (!$attachments instanceof AttachmentsTable) {
            throw new RuntimeException('Invalid attachments table.');
        }
        $values = $entity->user_data ?? [];
        foreach (self::FILE_MODELS as $field => $model) {
            $file = $entity->data[$field] ?? null;
            if (!$file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK) {
                continue;
            }

            $key = ['foreign_id' => $entity->id, 'model' => $model];
            $previous = $attachments->find()->where($key)->all();
            $name = basename(str_replace('\\', '/', (string)$file->getClientFilename()));
            if (in_array($name, ['', '.', '..'], true)) {
                throw new RuntimeException('Invalid attachment filename.');
            }
            $attachment = $attachments->newEmptyEntity();
            $attachment->patch($key + [
                'filename' => $name,
                'mimetype' => $file->getClientMediaType(),
                'filesize' => $file->getSize(),
            ]);
            $attachments->saveOrFail($attachment, ['uploadedFilename' => [$name => $file]]);
            new PendingUpload($attachments->getConnection(), $attachment->getFilePath());
            $values[$field] = $attachment->id;
            foreach ($previous as $old) {
                $attachments->deleteOrFail($old);
            }
            $json = json_encode($values, JSON_THROW_ON_ERROR);
            $entity->set(self::DATA_COLUMN, $json);
            $this->updateAll([self::DATA_COLUMN => $json], ['id' => $entity->id]);
        }
    }
}
