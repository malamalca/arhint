<?php
declare(strict_types=1);

namespace Crm\Mailer;

use App\Mailer\ArhintMailer;
use App\Model\Entity\User;
use Cake\Core\Configure;
use Cake\Log\Log;
use Cake\Mailer\Transport\DebugTransport;
use Cake\ORM\TableRegistry;
use Crm\Model\Entity\Adrema;
use Crm\Model\Entity\AdremasContact;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Throwable;

/**
 * @psalm-suppress UnusedClass
 */
class CrmMailer extends ArhintMailer
{
    /**
     * Send dopis
     *
     * @param \App\Model\Entity\User $sender Sender user entity
     * @param \Crm\Model\Entity\AdremasContact $address Contact entity
     * @param \Crm\Model\Entity\Adrema $adrema Adrema entity
     * @return void
     */
    public function dopis(User $sender, AdremasContact $address, Adrema $adrema): void
    {
        if (empty($address->contacts_email)) {
            throw new InvalidArgumentException('Contact has no email address');
        }
        $this
            ->setFrom($sender->email)
            ->setTo(trim((string)($address->contacts_email->email ?? '')))
            ->setSubject($adrema->user_data['subject'] ?? __d('crm', 'Adrema: {0}', $adrema->title))
            ->setViewVars(['user' => $sender, 'address' => $address, 'adrema' => $adrema, 'data' => $adrema->user_data])
            ->setEmailFormat('both')
            ->viewBuilder()
                ->setTemplate('Crm.dopis')
                ->setLayout('plain')
                ->addHelper('Html');

        $files = $adrema->attachments ?? [];
        if (!empty($adrema->user_data['atch'])) {
            $files[] = $adrema->formFile('atch') ?? throw new InvalidArgumentException('Missing attachment.');
        }
        $this->attachFiles($files);
    }

    /**
     * Application for an opinion
     *
     * @param \App\Model\Entity\User $sender Sender user entity
     * @param \Crm\Model\Entity\AdremasContact $address Contact entity
     * @param \Crm\Model\Entity\Adrema $adrema Adrema entity
     * @return void
     */
    public function sloMnenja(User $sender, AdremasContact $address, Adrema $adrema): void
    {
        $this->application($sender, $address, $adrema, 'slo_mnenja', 'Vloga za mnenje za gradnjo');
    }

    /**
     * Application for project conditions
     *
     * @param \App\Model\Entity\User $sender Sender user entity
     * @param \Crm\Model\Entity\AdremasContact $address Contact entity
     * @param \Crm\Model\Entity\Adrema $adrema Adrema entity
     * @return void
     */
    public function sloPogoji(User $sender, AdremasContact $address, Adrema $adrema): void
    {
        $this->application($sender, $address, $adrema, 'slo_pogoji', 'Vloga za projektne pogoje za gradnjo');
    }

    /**
     * Sends an application with the filled spreadsheet attached
     *
     * @param \App\Model\Entity\User $sender Sender user entity
     * @param \Crm\Model\Entity\AdremasContact $address Contact entity
     * @param \Crm\Model\Entity\Adrema $adrema Adrema entity
     * @param string $template Template name
     * @param string $subject Email subject
     * @return void
     */
    private function application(
        User $sender,
        AdremasContact $address,
        Adrema $adrema,
        string $template,
        string $subject,
    ): void {
        $this->setFrom($sender->email)
            ->setTo(trim((string)($address->contacts_email->email ?? '')))
            ->setSubject($subject)
            ->setViewVars(['user' => $sender, 'address' => $address, 'data' => $adrema->user_data, 'adrema' => $adrema])
            ->setEmailFormat('both')
            ->viewBuilder()
                ->setTemplate('Crm.' . $template)
                ->setLayout('plain')
                ->addHelper('Html');

        $attachment = $adrema->formFile('xls') ?? throw new InvalidArgumentException('Missing spreadsheet.');
        $spreadsheet = IOFactory::load($attachment->getFilePath());
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setCellValue('C32', $address->contact->title ?? '');
        $sheet->setCellValue('C33', (string)$address->contacts_address);
        if ($template === 'slo_mnenja') {
            $sheet->setCellValue('C34', (string)($address->user_data['opis'] ?? ''));
            $sheet->setCellValue('C38', (string)($address->user_data['stPogojev'] ?? ''));
            $sheet->setCellValue('C39', (string)($address->user_data['datumPogojev'] ?? ''));
        }
        ob_start();
        try {
            IOFactory::createWriter($spreadsheet, 'Xlsx')->save('php://output');
            $output = ob_get_contents();
        } finally {
            ob_end_clean();
            $spreadsheet->disconnectWorksheets();
        }
        $this->attachFiles(
            array_merge($address->attachments ?? [], $adrema->attachments ?? []),
            [$attachment->filename => ['data' => $output]],
        );
    }

    /**
     * Adds files to the message; attachment names must be unique
     *
     * @param array<\App\Model\Entity\Attachment> $files Attachment entities
     * @param array $attachments Attachments already prepared for the message
     * @return void
     */
    private function attachFiles(array $files, array $attachments = []): void
    {
        foreach ($files as $file) {
            if (isset($attachments[$file->filename])) {
                throw new InvalidArgumentException('Duplicate attachment name.');
            }
            $attachments[$file->filename] = $file->getFilePath();
        }
        $this->setAttachments($attachments);
    }

    /**
     * @var array{headers: string, message: string, ...}|null
     */
    private ?array $accepted = null;

    /** @return array{headers: string, message: string, ...}|null */
    private function acceptedMessage(): ?array
    {
        return $this->accepted;
    }

    /**
     * Cake calls this immediately after transport acceptance, before IMAP archiving.
     *
     * @param array{headers: string, message: string, ...} $contents Transport response.
     */
    protected function logDelivery(array $contents): void
    {
        $this->accepted = $contents;
        parent::logDelivery($contents);
    }

    /**
     * Render content and send email using configured transport.
     *
     * @param string $content Content.
     * @return array
     * @phpstan-return array{headers: string, message: string, ...}
     */
    public function deliver(?string $content = null): array
    {
        if (Configure::read('debug')) {
            $this->setTransport(new DebugTransport());
            $this->render((string)$content);

            return $this->getTransport()->send($this->getMessage());
        }

        $this->accepted = null;
        try {
            $ret = parent::deliver($content);
            $vars = $this->viewBuilder()->getVars();
            /** @var \App\Model\Table\LogsTable $LogsTable */
            $LogsTable = TableRegistry::getTableLocator()->get('App.Logs');
            $LogsTable::log(
                model: 'Adrema',
                foreignId: $this->viewBuilder()->getVar('adrema')->id,
                userId: $this->currentUser->id,
                action: 'AdremaEmail',
                details: json_encode([
                    'kind' => $vars['adrema']->kind,
                    'kind_type' => $vars['adrema']->kind_type,
                    'from' => $vars['user']->id ?? null,
                    'to' => $vars['address']->id ?? null,
                ], JSON_THROW_ON_ERROR),
            );
        } catch (Throwable $e) {
            $accepted = $this->acceptedMessage();
            if ($accepted === null) {
                throw $e;
            }
            // An archive or audit failure must never trigger another SMTP delivery.
            Log::error('CRM post-delivery operation failed: ' . $e->getMessage());
            $ret = $accepted;
        }

        return $ret;
    }
}
