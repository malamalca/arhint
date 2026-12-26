<?php
declare(strict_types=1);

namespace Crm\Lib;

use Cake\Database\Connection;
use Cake\Log\Log;
use Crm\Model\Entity\Adrema;
use LogicException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Throwable;

final class AdremaDelivery
{
    private const ACTIONS = ['dopis' => 'dopis', 'slo_pogoji' => 'sloPogoji', 'slo_mnenja' => 'sloMnenja'];

    /**
     * Constructor
     *
     * @param \Cake\Database\Connection $db Database connection.
     */
    public function __construct(private Connection $db)
    {
    }

    /** @param list<\Crm\Model\Entity\AdremasContact> $addresses */
    public function errors(Adrema $adrema, array $addresses): array
    {
        if ($adrema->kind !== 'email' || !isset(self::ACTIONS[$adrema->kind_type])) {
            return [__d('crm', 'Invalid email template.')];
        }
        if (!$addresses) {
            return [__d('crm', 'No recipients.')];
        }
        $errors = [];
        $files = $adrema->attachments ?? [];
        $application = $adrema->kind_type !== 'dopis';
        if ($application || !empty($adrema->user_data['atch'])) {
            $file = $adrema->formFile($application ? 'xls' : 'atch');
            if (!$file || !is_readable($file->getFilePath())) {
                return [__d('crm', 'The form attachment is missing.')];
            }
            if ($application) {
                try {
                    IOFactory::load($file->getFilePath())->disconnectWorksheets();
                } catch (Throwable) {
                    return [__d('crm', 'The spreadsheet cannot be opened.')];
                }
            }
            $files[] = $file;
        }
        $seen = [];
        foreach ($addresses as $index => $row) {
            $email = $row->deliveryAddress();
            if (
                !$row->belongsToMailing($adrema) ||
                !filter_var($email, FILTER_VALIDATE_EMAIL) ||
                ($application && !$row->contacts_address)
            ) {
                $errors[] = __d('crm', 'Check the contact and address in row {0}.', $index + 1);
                continue;
            }
            if (isset($seen[$email])) {
                $errors[] = __d('crm', 'Duplicate recipient in row {0}.', $index + 1);
            }
            $seen[$email] = true;
            $names = [];
            foreach (array_merge($files, $application ? ($row->attachments ?? []) : []) as $file) {
                if (
                    isset($names[$file->filename]) ||
                    !is_file($file->getFilePath()) ||
                    !is_readable($file->getFilePath())
                ) {
                    $errors[] = __d('crm', 'Missing or duplicate attachment: {0}', $file->filename);
                }
                $names[$file->filename] = true;
            }
        }

        return array_unique($errors);
    }

    /** @return array<string, string> */
    public function statuses(Adrema $adrema): array
    {
        $rows = $this->db->selectQuery(['recipient', 'status'], 'adrema_deliveries')
            ->where(['adrema_id' => $adrema->id, 'batch' => $adrema->mail_batch])
            ->execute()->fetchAll('assoc');

        return array_column($rows, 'status', 'recipient');
    }

    /** Reserve each destination before handing it to the transport. Never retry an uncertain delivery. */
    private function claim(Adrema $adrema, array $key): bool
    {
        return $this->db->transactional(function () use ($adrema, $key) {
            $batch = $this->db->selectQuery(['mail_batch'], 'adremas')
                ->where(['id' => $adrema->id, 'owner_id' => $adrema->owner_id])
                ->epilog('FOR UPDATE')->execute()->fetch('assoc');
            if (!$batch || (int)$batch['mail_batch'] !== $adrema->mail_batch) {
                return false;
            }
            $row = $this->db->selectQuery(['status'], 'adrema_deliveries')->where($key)->execute()->fetch('assoc');
            $values = ['status' => 'sending', 'modified' => date('Y-m-d H:i:s')];
            if (!$row) {
                $this->db->insertQuery('adrema_deliveries', $key + $values)->execute();

                return true;
            }

            return $this->db->updateQuery('adrema_deliveries')->set($values)
                ->where($key + ['status' => 'failed'])->execute()->rowCount() === 1;
        });
    }

    /** @param list<\Crm\Model\Entity\AdremasContact> $addresses */
    public function send(Adrema $adrema, array $addresses, callable $deliver, bool $simulate = false): array
    {
        $errors = $this->errors($adrema, $addresses);
        if ($errors) {
            return $errors;
        }
        $action = self::ACTIONS[$adrema->kind_type] ?? throw new LogicException('Unknown template.');
        foreach ($addresses as $row) {
            $email = $row->deliveryAddress();
            $key = ['adrema_id' => $adrema->id, 'batch' => $adrema->mail_batch, 'recipient' => $email];
            if (!$simulate && !$this->claim($adrema, $key)) {
                continue;
            }
            try {
                $deliver($action, $row);
                $status = 'sent';
            } catch (Throwable $e) {
                Log::error(sprintf('Adrema %s recipient %s: %s', $adrema->id, $row->id, $e->getMessage()));
                $errors[] = __d('crm', 'Delivery failed for {0}.', $email);
                $status = 'failed';
            }
            if (!$simulate) {
                $this->db->updateQuery('adrema_deliveries')
                    ->set(['status' => $status, 'modified' => date('Y-m-d H:i:s')])
                    ->where($key + ['status' => 'sending'])->execute();
            }
        }

        return $errors;
    }
}
