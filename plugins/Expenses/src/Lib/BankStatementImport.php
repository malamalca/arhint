<?php
declare(strict_types=1);

namespace Expenses\Lib;

use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;
use DOMDocument;
use DOMNode;
use DOMXPath;
use Genkgo\Camt\Config;
use Genkgo\Camt\DTO\Balance;
use Genkgo\Camt\DTO\Creditor;
use Genkgo\Camt\DTO\Debtor;
use Genkgo\Camt\DTO\IbanAccount;
use Genkgo\Camt\Exception\ReaderException;
use Genkgo\Camt\Reader;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Parses ISO 20022 camt.053 bank statement XML files using genkgo/camt.
 *
 * Returns an array suitable for creating BankStatement and BankStatementEntries entities.
 * A ZIP archive of statements (as exported by the bank) is read with xmlFiles().
 */
class BankStatementImport
{
    /**
     * Limits for a ZIP archive: number of XML files, size of one file and of all files unpacked.
     */
    public const MAX_ZIP_FILES = 1000;
    public const MAX_XML_BYTES = 10 * 1024 * 1024;
    public const MAX_ZIP_BYTES = 100 * 1024 * 1024;

    /**
     * Whether the content is a ZIP archive.
     *
     * @param string $content File content.
     * @return bool
     */
    public static function isZip(string $content): bool
    {
        return str_starts_with($content, "PK\x03\x04");
    }

    /**
     * XML files of an upload: the file itself, or the .xml files of a ZIP archive sorted by name.
     * Folders and other files of the archive are skipped.
     *
     * @param string $content File content (XML or ZIP).
     * @param string $name File name, used as the key of a single XML file.
     * @return array<string, string> File name => XML content.
     * @throws \RuntimeException When the archive cannot be read, is too large or has no XML file.
     */
    public function xmlFiles(string $content, string $name = 'statement.xml'): array
    {
        if (!self::isZip($content)) {
            return [$name => $content];
        }

        $tmp = tempnam(sys_get_temp_dir(), 'camt');
        if ($tmp === false || file_put_contents($tmp, $content) === false) {
            throw new RuntimeException(__d('expenses', 'The ZIP file could not be read.'));
        }
        try {
            $zip = new ZipArchive();
            if ($zip->open($tmp, ZipArchive::RDONLY) !== true) {
                throw new RuntimeException(__d('expenses', 'The ZIP file could not be read.'));
            }
            $files = [];
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $entryName = (string)($stat['name'] ?? '');
                if (str_ends_with($entryName, '/') || strtolower(pathinfo($entryName, PATHINFO_EXTENSION)) !== 'xml') {
                    continue;
                }
                $size = (int)($stat['size'] ?? 0);
                $total += $size;
                if (
                    count($files) >= self::MAX_ZIP_FILES
                    || $size > self::MAX_XML_BYTES
                    || $total > self::MAX_ZIP_BYTES
                ) {
                    throw new RuntimeException(__d('expenses', 'The ZIP file has too many or too large files.'));
                }
                // Read through a stream with a limit: the size in the archive header may be false.
                $stream = $zip->getStreamIndex($i);
                $xml = $stream === false ? false : stream_get_contents($stream, self::MAX_XML_BYTES + 1);
                if (is_resource($stream)) {
                    fclose($stream);
                }
                if ($xml === false) {
                    throw new RuntimeException(__d('expenses', 'The ZIP file could not be read.'));
                }
                if (strlen($xml) > self::MAX_XML_BYTES) {
                    throw new RuntimeException(__d('expenses', 'The ZIP file has too many or too large files.'));
                }
                $files[basename($entryName)] = $xml;
            }
            $zip->close();
        } finally {
            unlink($tmp);
        }

        if ($files === []) {
            throw new RuntimeException(__d('expenses', 'The ZIP file has no XML statement.'));
        }
        ksort($files, SORT_NATURAL);

        return $files;
    }

    /**
     * Imports statements from XML files (see xmlFiles()) in the order of account, sequence number and date.
     * A statement already imported for the company (same number) is skipped; a file that cannot be read
     * or saved is reported and the others are still imported.
     *
     * @param array<string, string> $files File name => XML content.
     * @param string $ownerId Company id.
     * @param string $userId Importing user id.
     * @return array{
     *     imported: array<\Expenses\Model\Entity\BankStatement>,
     *     skipped: array<array{file: string, no: string, id: string}>,
     *     errors: array<array{file: string, message: string}>
     * }
     */
    public function importFiles(array $files, string $ownerId, string $userId): array
    {
        $result = ['imported' => [], 'skipped' => [], 'errors' => []];

        $parsed = [];
        foreach ($files as $file => $xml) {
            try {
                $parsed[] = ['file' => (string)$file] + $this->parse($xml);
            } catch (RuntimeException $e) {
                $result['errors'][] = ['file' => (string)$file, 'message' => $e->getMessage()];
            } catch (Throwable $e) {
                $result['errors'][] = [
                    'file' => (string)$file,
                    'message' => __d('expenses', 'Invalid XML file: {0}', $e->getMessage()),
                ];
            }
        }
        usort($parsed, fn(array $a, array $b): int => [
            $a['statement']['iban'], $a['statement']['seq_no'] ?? 0, $a['statement']['dat_issue'],
        ] <=> [
            $b['statement']['iban'], $b['statement']['seq_no'] ?? 0, $b['statement']['dat_issue'],
        ]);

        /** @var \Expenses\Model\Table\BankStatementsTable $Statements */
        $Statements = TableRegistry::getTableLocator()->get('Expenses.BankStatements');
        foreach ($parsed as $item) {
            $existing = $Statements->find()
                ->select(['id'])
                ->where(['BankStatements.owner_id' => $ownerId, 'BankStatements.no' => $item['statement']['no']])
                ->first();
            if ($existing !== null) {
                $result['skipped'][] = [
                    'file' => $item['file'],
                    'no' => (string)$item['statement']['no'],
                    'id' => (string)$existing->id,
                ];
                continue;
            }

            $statement = $Statements->patchEntity($Statements->newEmptyEntity(), array_merge($item['statement'], [
                'owner_id' => $ownerId,
                'user_id' => $userId,
                'dat_import' => DateTime::now(),
                'bank_statement_entries' => $item['entries'],
            ]), ['associated' => ['BankStatementEntries']]);
            if ($Statements->save($statement, ['associated' => ['BankStatementEntries']])) {
                $result['imported'][] = $statement;
                continue;
            }

            $errors = $statement->getErrors();
            foreach ($statement->bank_statement_entries ?? [] as $i => $entry) {
                if ($entry->getErrors() !== []) {
                    $errors['transactions'][$i] = $entry->getErrors();
                }
            }
            $result['errors'][] = [
                'file' => $item['file'],
                'message' => __d(
                    'expenses',
                    'The statement could not be saved. Errors: {0}',
                    json_encode($errors) ?: '[]',
                ),
            ];
        }

        return $result;
    }

    /**
     * Purpose code (Purp/Cd) of the first transaction of each entry, in document order.
     * genkgo/camt does not read it.
     *
     * @param string $xmlContent Raw XML content.
     * @return array<int, string|null>
     */
    public function purposes(string $xmlContent): array
    {
        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = trim($xmlContent) !== '' && $dom->loadXML($xmlContent, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded) {
            return [];
        }
        $xpath = new DOMXPath($dom);
        $purposes = [];
        $entries = $xpath->query('//*[local-name()="Stmt"][1]/*[local-name()="Ntry"]');
        foreach ($entries ?: [] as $entry) {
            if (!$entry instanceof DOMNode) {
                continue;
            }
            $code = $xpath->evaluate(
                'string(.//*[local-name()="TxDtls"][1]/*[local-name()="Purp"]/*[local-name()="Cd"])',
                $entry,
            );
            $code = trim((string)$code);
            $purposes[] = $code === '' ? null : $code;
        }

        return $purposes;
    }

    /**
     * Parse a camt.053 XML string.
     *
     * @param string $xmlContent Raw XML content.
     * @return array<string, mixed> Parsed data with 'statement' and 'entries' keys.
     * @throws \RuntimeException When the XML is invalid or missing required elements.
     */
    public function parse(string $xmlContent): array
    {
        $reader = new Reader(Config::getDefault());

        try {
            $message = $reader->readString($xmlContent);
        } catch (ReaderException $e) {
            throw new RuntimeException(__d('expenses', 'Invalid XML file: {0}', $e->getMessage()), 0, $e);
        }

        $records = $message->getRecords();
        if (empty($records)) {
            throw new RuntimeException(__d('expenses', 'No statement found in XML file.'));
        }

        /** @var \Genkgo\Camt\Camt053\DTO\Statement $stmt */
        $stmt = $records[0];

        $stmtId = $stmt->getId();
        $seqNoRaw = $stmt->getLegalSequenceNumber();
        $seqNo = $seqNoRaw !== null && $seqNoRaw !== '' ? (int)$seqNoRaw : null;

        // IBAN
        $account = $stmt->getAccount();
        if (!($account instanceof IbanAccount)) {
            throw new RuntimeException(__d('expenses', 'Missing IBAN in XML file.'));
        }
        $iban = (string)$account->getIban();

        // Date from createdOn
        $datIssue = $stmt->getCreatedOn()->format('Y-m-d');

        // Balances
        $currency = 'EUR';
        $openingBal = 0.0;
        $closingBal = 0.0;

        foreach ($stmt->getBalances() as $balance) {
            $money = $balance->getAmount();
            $currency = $money->getCurrency()->getCode();
            // moneyphp stores amounts in minor units (cents); use abs() as sign is conveyed by CdtDbtInd
            $amount = abs((float)$money->getAmount() / 100);

            if ($balance->getType() === Balance::TYPE_OPENING) {
                $openingBal = $amount;
            } elseif ($balance->getType() === Balance::TYPE_CLOSING) {
                $closingBal = $amount;
            }
        }

        $saldo = $closingBal - $openingBal;

        // Entries
        $entries = [];
        $totalCredit = 0.0;
        $totalDebit = 0.0;
        $countCredit = 0;
        $countDebit = 0;

        $purposes = $this->purposes($xmlContent);

        foreach ($stmt->getEntries() as $index => $entry) {
            $entryMoney = $entry->getAmount();
            $entryAmount = abs((float)$entryMoney->getAmount() / 100);
            $indicator = $entry->getCreditDebitIndicator() ?? '';

            $credit = '0.00';
            $debit = '0.00';
            if ($indicator === 'CRDT') {
                $credit = number_format($entryAmount, 2, '.', '');
                $totalCredit += $entryAmount;
                $countCredit++;
            } else {
                $debit = number_format($entryAmount, 2, '.', '');
                $totalDebit += $entryAmount;
                $countDebit++;
            }

            $bookingDate = $entry->getBookingDate()?->format('Y-m-d');
            $entryRef = $entry->getAccountServicerReference() ?? '';

            $client = '';
            $counterIban = '';
            $ref = '';
            $descript = '';

            $detail = $entry->getTransactionDetail();
            if ($detail !== null) {
                // Counterparty name and IBAN
                foreach ($detail->getRelatedParties() as $relatedParty) {
                    $partyType = $relatedParty->getRelatedPartyType();
                    $partyAccount = $relatedParty->getAccount();

                    // For CRDT the payer is the Debtor; for DBIT the payee is the Creditor
                    $isCounterparty = ($indicator === 'CRDT' && $partyType instanceof Debtor)
                        || ($indicator === 'DBIT' && $partyType instanceof Creditor);

                    if ($isCounterparty) {
                        $client = (string)($partyType->getName() ?? '');
                        if ($partyAccount instanceof IbanAccount) {
                            $counterIban = (string)$partyAccount->getIban();
                        }
                        break;
                    }
                }

                // Remittance information
                $remittance = $detail->getRemittanceInformation();
                if ($remittance !== null) {
                    // Structured: creditor reference + additional info
                    foreach ($remittance->getStructuredBlocks() as $block) {
                        $cri = $block->getCreditorReferenceInformation();
                        if ($cri !== null && $ref === '') {
                            $ref = (string)($cri->getRef() ?? '');
                        }
                        if ($descript === '') {
                            $descript = (string)($block->getAdditionalRemittanceInformation() ?? '');
                        }
                    }
                    // Unstructured fallback
                    if ($descript === '') {
                        foreach ($remittance->getUnstructuredBlocks() as $unstructured) {
                            $descript = $unstructured->getMessage();
                            break;
                        }
                    }
                }
            }

            $entries[] = [
                'no' => $entryRef,
                'client' => $client,
                'descript' => $descript,
                'credit' => $credit,
                'debit' => $debit,
                'iban' => $counterIban,
                'ref' => $ref,
                'purpose' => $purposes[$index] ?? null,
                'dat_issue' => $bookingDate,
            ];
        }

        return [
            'statement' => [
                'no' => $stmtId,
                'seq_no' => $seqNo,
                'kind' => 'camt.053',
                'iban' => $iban,
                'dat_issue' => $datIssue,
                'currency' => $currency,
                'total_credit' => number_format($totalCredit, 2, '.', ''),
                'total_debit' => number_format($totalDebit, 2, '.', ''),
                'count_credit' => $countCredit,
                'count_debit' => $countDebit,
                'saldo' => number_format($saldo, 2, '.', ''),
                'balance' => number_format($openingBal, 2, '.', ''),
            ],
            'entries' => $entries,
        ];
    }
}
