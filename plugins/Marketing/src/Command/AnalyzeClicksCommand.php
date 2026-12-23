<?php
declare(strict_types=1);

namespace Marketing\Command;

use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;

class AnalyzeClicksCommand extends Command
{
    /**
     * @return string
     */
    public static function defaultName(): string
    {
        return 'marketing analyze_clicks';
    }

    /**
     * @param \Cake\Console\ConsoleOptionParser $parser Parser.
     * @return \Cake\Console\ConsoleOptionParser
     */
    public function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return parent::buildOptionParser($parser)
            ->setDescription('Reclassify recorded marketing clicks and rebuild counts without sending mail.');
    }

    /**
     * @param \Cake\Console\Arguments $args Arguments.
     * @param \Cake\Console\ConsoleIo $io Console.
     * @return int
     */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        /** @var \Marketing\Model\Table\MarketingClicksTable $clicks */
        $clicks = $this->fetchTable('Marketing.MarketingClicks');
        $count = $clicks->analyzeCampaigns(all: true);
        $io->out(sprintf('Rebuilt click counts for %d campaigns.', $count));

        return static::CODE_SUCCESS;
    }
}
