<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class AddMarketingMessageUnsubscribedAt extends BaseMigration
{
    /**
     * @return void
     */
    public function change(): void
    {
        $this->table('marketing_messages')
            ->addColumn('unsubscribed_at', 'datetime', ['default' => null, 'null' => true])
            ->addIndex(['campaign_id', 'unsubscribed_at'])
            ->update();
    }
}
