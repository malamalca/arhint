<?php
declare(strict_types=1);

namespace Marketing\Test\Fixture;

use Cake\TestSuite\Fixture\TestFixture;

class MarketingCampaignsTagsFixture extends TestFixture
{
    /**
     * @return void
     */
    public function init(): void
    {
        $this->records = [
            ['campaign_id' => MARKETING_CAMPAIGN_1, 'tag_id' => MarketingTagsFixture::NEWS],
        ];
        parent::init();
    }
}
