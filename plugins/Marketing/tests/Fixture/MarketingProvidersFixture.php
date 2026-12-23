<?php
declare(strict_types=1);

namespace Marketing\Test\Fixture;

use Cake\TestSuite\Fixture\TestFixture;

/**
 * An SES provider with a daily quota of 3 (credentials are set by the tests).
 */
class MarketingProvidersFixture extends TestFixture
{
    /**
     * @return void
     */
    public function init(): void
    {
        $this->records = [
            [
                'id' => MARKETING_PROVIDER_1,
                'owner_id' => COMPANY_FIRST,
                'title' => 'SES',
                'kind' => 'ses',
                'settings' => null,
                'per_second' => 1000,
                'per_hour' => null,
                'per_day' => 3,
                'webhook_token' => 'secret-token-1',
                'is_default' => false,
                'active' => true,
                'created' => '2026-12-01 08:00:00',
                'modified' => '2026-12-01 08:00:00',
            ],
        ];
        parent::init();
    }
}
