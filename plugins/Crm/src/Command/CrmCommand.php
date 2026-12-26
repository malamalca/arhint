<?php
declare(strict_types=1);

namespace Crm\Command;

if (!defined('STDIN')) {
    define('STDIN', fopen('php://stdin', 'r'));
}

use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\ORM\TableRegistry;
use Crm\Lib\ContactsMerge;
use RuntimeException;

/**
 * Various health routines.
 */
class CrmCommand extends Command
{
    /**
     * Start the Command and interactive console.
     *
     * @param \Cake\Console\Arguments $args The command arguments.
     * @param \Cake\Console\ConsoleIo $io The console io
     * @return int|null The exit code or null for success
     */
    public function execute(Arguments $args, ConsoleIo $io): ?int
    {
        switch ($args->getArgumentAt(0)) {
            case 'deleteStaleRecords':
                $ContactsEmails = TableRegistry::getTableLocator()->get('Crm.ContactsEmails');
                $this->deleteStaleRecords($ContactsEmails);

                $ContactsAddresses = TableRegistry::getTableLocator()->get('Crm.ContactsAddresses');
                $this->deleteStaleRecords($ContactsAddresses);

                $ContactsPhones = TableRegistry::getTableLocator()->get('Crm.ContactsPhones');
                $this->deleteStaleRecords($ContactsPhones);

                $ContactsAccounts = TableRegistry::getTableLocator()->get('Crm.ContactsAccounts');
                $this->deleteStaleRecords($ContactsAccounts);

                break;
            case 'findDuplicates':
                return $this->findDuplicates($io);
            case 'rebuildSearchIndex':
                /** @var \Crm\Model\Table\ContactsTable $ContactsTable */
                $ContactsTable = TableRegistry::getTableLocator()->get('Crm.Contacts');
                /** @var \Crm\Model\Table\ContactsSearchIndexTable $ContactsSearchIndexTable */
                $ContactsSearchIndexTable = TableRegistry::getTableLocator()->get('Crm.ContactsSearchIndex');

                $q = $ContactsTable->find()->select();
                foreach ($q->all() as $contact) {
                    $ContactsSearchIndexTable->updateContactIndex($contact->id);
                }
                break;
            default:
                $io->out('Available subcommands: deleteStaleRecords, findDuplicates, rebuildSearchIndex');
        }

        return null;
    }

    /** Merge a whole tax-number group atomically, using the same rules as the web UI. */
    public function findDuplicates(ConsoleIo $io): int
    {
        $contacts = TableRegistry::getTableLocator()->get('Crm.Contacts');
        $merger = new ContactsMerge();
        $query = $contacts->find();
        $groups = $query->select(['owner_id', 'kind', 'tax_no', 'total' => $query->func()->count('*')])
            ->where(['tax_no IS NOT' => null, 'tax_no !=' => ''])
            ->groupBy(['owner_id', 'kind', 'tax_no'])->having(['total >' => 1])->all();
        $exit = static::CODE_SUCCESS;
        foreach ($groups as $group) {
            $filter = $group->extract(['owner_id', 'kind', 'tax_no']);
            $rows = $contacts->find()->where($filter)->orderBy(['id' => 'ASC'])->all()->toList();
            $io->out(sprintf('Company %s, tax number %s', $group->owner_id, $group->tax_no));
            foreach ($rows as $i => $contact) {
                $io->out(sprintf('%d. %s (%s)', $i, $contact->title, $contact->id));
            }
            $options = array_map('strval', array_keys($rows));
            $answer = $io->askChoice('Contact to keep, or S to skip', [...$options, 'S'], 'S');
            if ($answer === 'S') {
                continue;
            }

            $keep = $rows[(int)$answer];
            unset($rows[(int)$answer]);
            if ($io->askChoice('Merge all listed contacts into ' . $keep->title . '?', ['Y', 'N'], 'N') !== 'Y') {
                continue;
            }
            try {
                $contacts->getConnection()->transactional(function () use ($merger, $keep, $rows): void {
                    $kept = $merger->getContact($keep->id);
                    foreach ($rows as $remove) {
                        $other = $merger->getContact($remove->id);
                        if ($kept->tax_no !== $keep->tax_no || $other->tax_no !== $remove->tax_no) {
                            throw new RuntimeException('Tax numbers changed. Please review these contacts again.');
                        }
                        $kept = $merger->merge($kept, $other);
                    }
                });
                $io->success('Contacts merged.');
            } catch (RuntimeException $e) {
                $io->error('Merge rolled back: ' . $e->getMessage());
                $exit = static::CODE_ERROR;
            }
        }

        return $exit;
    }

    /**
     * Delete records that do not have owner
     *
     * @param \Cake\ORM\Table $class TableClass
     * @return void
     */
    private function deleteStaleRecords(object $class): void
    {
        $Contacts = TableRegistry::getTableLocator()->get('Crm.Contacts');

        $q = $class->find();

        $staleRecords = $q
            ->select()
            ->all();

        foreach ($staleRecords as $rec) {
            $count = $Contacts->find()->select(['id'])->where(['id' => $rec->contact_id])->count();
            if ($count == 0) {
                //var_dump($rec);
                $class->delete($rec);
            }
        }
    }
}
