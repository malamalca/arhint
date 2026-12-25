<?php
declare(strict_types=1);

namespace Documents\Model\Table;

use Documents\Model\Entity\Document;
use Documents\Model\Entity\Invoice;
use Documents\Model\Entity\TravelOrder;

trait NumberedSaveTrait
{
    /** Reserve and persist in a single transaction, including association failures. */
    public function saveNumbered(Document|Invoice|TravelOrder $record, array $options = []): bool
    {
        if ($record->hasErrors()) {
            return false;
        }

        return $this->getConnection()->transactional(function () use ($record, $options): bool {
            if ($record->isNew()) {
                $record->getNextCounterNo();
            }

            return !$record->hasErrors() && $this->save($record, $options) !== false;
        });
    }
}
