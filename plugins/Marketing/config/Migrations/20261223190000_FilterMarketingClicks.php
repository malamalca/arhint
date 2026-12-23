<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class FilterMarketingClicks extends BaseMigration
{
    public function change(): void
    {
        $this->table('marketing_clicks')
            ->addColumn('is_bot', 'boolean', ['default' => false, 'null' => false])
            ->addColumn('bot_reason', 'string', ['limit' => 32, 'null' => true, 'default' => null])
            ->addColumn('bot_score', 'integer', ['default' => 0, 'null' => false])
            ->addColumn('analyzed', 'boolean', ['default' => false, 'null' => false])
            ->addIndex(['analyzed', 'campaign_id'])
            ->update();
        $this->table('marketing_links')
            ->addColumn('bot_clicks', 'integer', ['default' => 0, 'null' => false])
            ->update();
    }
}
