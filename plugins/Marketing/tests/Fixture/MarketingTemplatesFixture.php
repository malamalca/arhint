<?php
declare(strict_types=1);

namespace Marketing\Test\Fixture;

use Cake\TestSuite\Fixture\TestFixture;

/**
 * One template with an unsubscribe link of its own.
 */
class MarketingTemplatesFixture extends TestFixture
{
    /**
     * @return void
     */
    public function init(): void
    {
        $this->records = [
            [
                'id' => MARKETING_TEMPLATE_1,
                'owner_id' => COMPANY_FIRST,
                'title' => 'Basic',
                'body' => '<div class="wrap">{{content}}<p><a href="{{unsubscribe_url}}">Odjava</a></p></div>',
                'styles' => '.wrap { color: #333; }',
                'created' => '2026-12-01 08:00:00',
                'modified' => '2026-12-01 08:00:00',
            ],
        ];
        parent::init();
    }
}
