<?php
declare(strict_types=1);

namespace Cde\View;

use App\View\AppView;

class PortalView extends AppView
{
    /**
     * The portal uses stacked labels instead of the application's floating labels.
     */
    public function initialize(): void
    {
        parent::initialize();
        $this->Form->setTemplates(['formGroup' => '{{label}}{{input}}']);
    }
}
