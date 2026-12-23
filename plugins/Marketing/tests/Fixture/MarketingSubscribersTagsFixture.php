<?php
declare(strict_types=1);

namespace Marketing\Test\Fixture;

use Cake\TestSuite\Fixture\TestFixture;

class MarketingSubscribersTagsFixture extends TestFixture
{
    /**
     * @return void
     */
    public function init(): void
    {
        $this->records = [
            ['subscriber_id' => MARKETING_SUBSCRIBER_1, 'tag_id' => MarketingTagsFixture::NEWS],
            ['subscriber_id' => MARKETING_SUBSCRIBER_2, 'tag_id' => MarketingTagsFixture::NEWS],
            ['subscriber_id' => MARKETING_SUBSCRIBER_2, 'tag_id' => MarketingTagsFixture::VIP],
            ['subscriber_id' => MARKETING_SUBSCRIBER_3, 'tag_id' => MarketingTagsFixture::VIP],
            ['subscriber_id' => MARKETING_SUBSCRIBER_4, 'tag_id' => MarketingTagsFixture::NEWS],
        ];
        parent::init();
    }
}
