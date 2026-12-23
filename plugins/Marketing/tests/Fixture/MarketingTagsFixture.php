<?php
declare(strict_types=1);

namespace Marketing\Test\Fixture;

use Cake\TestSuite\Fixture\TestFixture;

class MarketingTagsFixture extends TestFixture
{
    public const NEWS = '00000001-0000-0024-0000-000000000001';
    public const VIP = '00000002-0000-0024-0000-000000000002';

    /**
     * @return void
     */
    public function init(): void
    {
        $this->records = [
            ['id' => self::NEWS, 'owner_id' => COMPANY_FIRST, 'name' => 'news'],
            ['id' => self::VIP, 'owner_id' => COMPANY_FIRST, 'name' => 'vip'],
        ];
        parent::init();
    }
}
