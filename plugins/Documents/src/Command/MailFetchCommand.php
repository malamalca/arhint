<?php
declare(strict_types=1);

namespace Documents\Command;

use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Documents\Lib\MailFetch;
use Throwable;

/**
 * Imports unread e-mails of the mailbox in `Documents.mailFetch` as received documents.
 *
 * The hourly heartbeat (`bin/cake hourly`) runs the same when `Documents.mailFetch.enabled` is set; this command
 * is for a run by hand and for a look at the waiting messages (--dry-run).
 */
class MailFetchCommand extends Command
{
    /**
     * @return string
     */
    public static function defaultName(): string
    {
        return 'documents mail_fetch';
    }

    /**
     * @param \Cake\Console\ConsoleOptionParser $parser Parser.
     * @return \Cake\Console\ConsoleOptionParser
     */
    public function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return parent::buildOptionParser($parser)
            ->setDescription('Import unread e-mails of the configured mailbox (Documents.mailFetch) as documents.')
            ->addOption('dry-run', [
                'boolean' => true,
                'help' => 'Only list the unread messages; save nothing and leave them unread.',
            ])
            ->addOption('limit', [
                'help' => 'Most messages in this run (default Documents.mailFetch.limit).',
            ]);
    }

    /**
     * @param \Cake\Console\Arguments $args Arguments.
     * @param \Cake\Console\ConsoleIo $io Console.
     * @return int
     */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $limit = $args->getOption('limit');
        $dryRun = (bool)$args->getOption('dry-run');

        try {
            $result = MailFetch::fromConfig()->run($dryRun, $limit !== null ? (int)$limit : null);
        } catch (Throwable $e) {
            $io->error('Mail fetch failed: ' . $e->getMessage());

            return static::CODE_ERROR;
        }

        $io->out(sprintf('Unread messages: %d', $result['found']));
        foreach ($result['imported'] as $mail) {
            $io->out(sprintf(
                '  %s %s (%d attachments)%s',
                $dryRun ? '-' : '+',
                $mail['subject'],
                $mail['attachments'],
                isset($mail['no']) ? ' -> ' . $mail['no'] : '',
            ));
        }
        foreach ($result['failed'] as $mail) {
            $io->err(sprintf('  ! %s: %s', $mail['subject'] ?? $mail['uid'], $mail['error']));
        }

        return $result['failed'] ? static::CODE_ERROR : static::CODE_SUCCESS;
    }
}
