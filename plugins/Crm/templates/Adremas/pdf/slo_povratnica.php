<?php
foreach ($addresses as $address) {
    $source = $address;
    if (!empty($address->contacts_address)) {
        $source = $address->contacts_address;
    }

    $this->addPage();

    $topX = 10;

    $this->Text(7, $topX, $adrema->user_data['sprejemna_posta'] ?? '');
    $this->Text(62, $topX, $adrema->user_data['datum'] ?? '');

    $this->Text(123, $topX * 6, $sender->title);
    $this->Text(123, $topX * 6 + 9, $sender->primary_address->street ?? '');
    $this->Text(123, $topX * 6 + 18, trim(($sender->primary_address->zip ?? '') . ' ' . ($sender->primary_address->city ?? '')));

    $this->Text(7, $topX + 5, $address->contact->title);
    $this->Text(7, $topX + 10, $source->street);
    $this->Text(7, $topX + 15, $source->zip . ' ' . $source->city);

    $fs = $this->getFontSizePt();
    $this->SetFontSize(7);
    $this->Text(123, $topX * 6 + 4, $adrema->user_data['podnaslov'] ?? '');

    $this->SetFontSize($fs);
}
