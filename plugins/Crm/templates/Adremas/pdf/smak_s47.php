<?php
    $col_spacing = 67;
    $row_spacing = 43;
    $margin_top = 6;
    $margin_left = 10;
    $line_spacing = 5;

    $row = max(1, min(7, (int)($adrema->user_data['start_row'] ?? 1)));
    $col = max(1, min(3, (int)($adrema->user_data['start_col'] ?? 1)));
    $start_no = ($row - 1) * 3 + $col;

    $this->addPage();
$i = 0;

foreach ($addresses as $address) {
    $source = $address;
    if (!empty($address->contacts_address)) {
        $source = $address->contacts_address;
    }

    $full_position = $start_no + $i - 1;
    if (($full_position % 21 == 0) && ($full_position > 0)) {
        $this->addPage();
    }

    $position = $full_position % 21;
    $position_row = intdiv($position, 3);
    $position_col = $position % 3;

    $top_x = $margin_left + $col_spacing * $position_col;
    $top_y = $margin_top + $row_spacing * $position_row;

    $this->setXY($top_x, $top_y);
    $this->multiCell(60, 0, implode(PHP_EOL, array_filter([
        $address->contact->title,
        $source->street,
        PHP_EOL . trim($source->zip) . ' ' . $source->city,
    ])), 0, 'L');

    $i++;
}
