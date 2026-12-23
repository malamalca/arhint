<?php
declare(strict_types=1);

namespace Marketing\Test\Fixture;

use Cake\TestSuite\Fixture\TestFixture;

/**
 * A draft campaign to subscribers with "news", through the SES provider, with two links.
 */
class MarketingCampaignsFixture extends TestFixture
{
    /**
     * @return void
     */
    public function init(): void
    {
        $this->records = [
            [
                'id' => MARKETING_CAMPAIGN_1,
                'owner_id' => COMPANY_FIRST,
                'name' => 'December news',
                'subject' => 'News {{name}}',
                'from_name' => 'Arhim',
                'from_email' => 'info@example.com',
                'reply_to' => null,
                'template_id' => MARKETING_TEMPLATE_1,
                'provider_id' => MARKETING_PROVIDER_1,
                'track_clicks' => true,
                'content' => '<p>Hello {{name}},</p><p><a href="https://example.com/a?x=1&amp;y=2">A</a> '
                    . '<a href="https://example.com/b">B</a> <a href="https://example.com/a?x=1&amp;y=2">A again</a> '
                    . '<a href="mailto:info@example.com">mail</a></p>',
                'status' => 'draft',
                'scheduled' => null,
                'started' => null,
                'finished' => null,
                'created' => '2026-12-01 08:00:00',
                'modified' => '2026-12-01 08:00:00',
            ],
        ];
        parent::init();
    }
}
