<?php
use Cake\ORM\TableRegistry;
use Cake\Utility\Xml;
use Documents\Model\Entity\Invoice;

$transformed = ['Invoice' => [
    '@xmlns' => 'urn:eslog:2.00',
    'xmlns:xsi' => 'http://www.w3.org/2001/XMLSchema-instance',
]];

$i = 0;
foreach ((array)$invoices as $invoice) {
    $reverse = (bool)$invoice->inversed_tax;
    // references: payment reference (PQ) and linked documents as purchase order references (ON)
    $references = [
        0 => [
            'S_RFF' => [
                'C_C506' => [
                    'D_1153' => 'PQ',
                    'D_1154' => $invoice->pmt_type . $invoice->pmt_module . $invoice->pmt_ref,
                ],
            ],
        ],
    ];
    if (!empty($invoice->id)) {
        /** @var \Documents\Model\Table\DocumentsLinksTable $DocumentsLinks */
        $DocumentsLinks = TableRegistry::getTableLocator()->get('Documents.DocumentsLinks');
        foreach ($DocumentsLinks->linkedDocumentNumbers((string)$invoice->id) as $linkedNo) {
            $references[] = [
                'S_RFF' => [
                    'C_C506' => [
                        'D_1153' => 'ON',
                        'D_1154' => mb_substr($linkedNo, 0, 70),
                    ],
                ],
            ];
        }
    }

    $transformed['Invoice']['M_INVOIC'][$i] = [
        '@Id' => 'data',
        // message header
        'S_UNH' => [
            // message id
            'D_0062' => '534535345',
            'C_S009' => [
                'D_0065' => 'INVOIC', // message type
                'D_0052' => 'D', // version number; D=Draft
                'D_0054' => '01B', // message release number
                'D_0051' => 'UN', // controlling agency
            ],
        ],
        'S_BGM' => [
            'C_C002' => [
                'D_1001' => '380', // 380 - račun; 381 - dobropis; 325 - predračun; 386 - avansni račun
            ],
            'C_C106' => [
                'D_1004' => h($invoice->no),
            ],
        ],
        'S_DTM' => [
            0 => [
                'C_C507' => [
                    'D_2005' => '137', // invoice date-time
                    'D_2380' => (string)$invoice->dat_issue->toDateString(),
                ],
            ],
            1 => [
                'C_C507' => [
                    'D_2005' => '35', // delivery date-time
                    'D_2380' => (string)$invoice->dat_service->toDateString(),
                ],
            ],
        ],
        'S_FTX' => [
            'D_4451' => 'DOC', // documentation instructions
            'C_C107' => [
                'D_4441' => 'P1', // business process type
            ],
            'C_C108' => [
                'D_4440' => 'urn:cen.eu:en16931:2017',
            ],
        ],
        // payment reference and linked documents
        'G_SG1' => $references,

        'G_SG2' => [
            0 => [
                // buyer
                'S_NAD' => [
                    'D_3035' => 'BY',
                    'C_C080' => [
                        'D_3036' => $invoice->buyer->title,
                    ],
                    'C_C059' => [
                        'D_3042' => $invoice->buyer->street,
                    ],
                    'D_3164' => $invoice->buyer->city,
                    'C_C819' => null,
                    'D_3251' => $invoice->buyer->zip,
                    'D_3207' => $invoice->buyer->country_code ?? 'SI',
                ],
                // buyer's bank account
                'S_FII' => [
                    'D_3035' => 'BB',
                    'C_C078' => [
                        'D_3194' => $invoice->buyer->iban,
                    ],
                ],
                'G_SG3' => [
                    // company registration number
                    0 => ['S_RFF' => [
                        'C_C506' => [
                            'D_1153' => '0199',
                            'D_1154' => $invoice->buyer->mat_no,
                        ],
                    ]],
                    2 => [
                        'S_RFF' => [
                            'C_C506' => [
                                'D_1153' => 'VA',
                                'D_1154' => $invoice->buyer->tax_no,
                            ],
                        ],
                    ],
                ],
                'G_SG5' => [
                    'S_CTA' => [
                        'D_3139' => 'IC',
                    ],
                    'S_COM' => [
                        'C_C076' => [
                            'D_3148' => $invoice->buyer->email,
                            'D_3155' => 'EM',
                        ],
                    ],
                ],
            ],
            1 => [
                'S_NAD' => [
                    'D_3035' => 'SE',
                    'C_C080' => [
                        'D_3036' => $invoice->issuer->title,
                    ],
                    'C_C059' => [
                        'D_3042' => $invoice->issuer->street,
                    ],
                    'D_3164' => $invoice->issuer->city,
                    'C_C819' => null,
                    'D_3251' => $invoice->issuer->zip,
                    'D_3207' => $invoice->issuer->country_code ?? 'SI',
                ],
                'S_FII' => [
                    'D_3035' => 'RB',
                    'C_C078' => [
                        'D_3194' => $invoice->issuer->iban,
                    ],
                    'C_C088' => [
                        'D_3433' => str_pad((string)$invoice->issuer->bic, 11, 'X'),
                    ],
                ],
                'G_SG3' => [
                    // company registration number
                    0 => ['S_RFF' => [
                        'C_C506' => [
                            'D_1153' => '0199',
                            'D_1154' => $invoice->issuer->mat_no,
                        ],
                    ]],
                    2 => ['S_RFF' => [
                        'C_C506' => [
                            'D_1153' => 'VA',
                            'D_1154' => $invoice->issuer->tax_no,
                        ],
                    ]],
                    3 => ['S_RFF' => [
                        'C_C506' => [
                            'D_1153' => 'AHP',
                            'D_1154' => $invoice->issuer->tax_no,
                        ],
                    ]],
                ],
                'G_SG5' => [
                    'S_CTA' => [
                        'D_3139' => 'IC',
                    ],
                    'S_COM' => [
                        'C_C076' => [
                            'D_3148' => $invoice->issuer->email,
                            'D_3155' => 'EM',
                        ],
                    ],
                ],
            ],
        ],

        // reference currency
        'G_SG7' => [
            'S_CUX' => [
                'C_C504' => [
                    'D_6347' => '2',
                    'D_6345' => 'EUR',
                ],
            ],
        ],

        // payment therms
        'G_SG8' => [
            'S_PAT' => [
                'D_4279' => '1',
            ],
            'S_DTM' => [
                'C_C507' => [
                    'D_2005' => '13',
                    'D_2380' => $invoice->dat_expire->toDateString(),
                ],
            ],
            'S_PAI' => [
                'C_C534' => [
                    'D_4461' => '30', // payment means
                ],
            ],
        ],
    ];

    if ($reverse) {
        $message = &$transformed['Invoice']['M_INVOIC'][$i];
        $message['S_FTX'] = [
            $message['S_FTX'],
            ['D_4451' => 'AGM', 'C_C108' => ['D_4440' => Invoice::REVERSE_CHARGE_NOTICE]],
        ];
        unset($message);
    }

    // Optional partner data (e-mail, bank account, registration number) is left out when
    // empty, because the eSlog 2.0 schema does not accept empty elements.
    foreach ($transformed['Invoice']['M_INVOIC'][$i]['G_SG2'] as $partnerKey => $partner) {
        $partnerRef = &$transformed['Invoice']['M_INVOIC'][$i]['G_SG2'][$partnerKey];

        $partnerEmail = $partner['G_SG5']['S_COM']['C_C076']['D_3148'] ?? null;
        if (isset($partner['G_SG5']) && trim((string)$partnerEmail) === '') {
            unset($partnerRef['G_SG5']);
        }

        $partnerIban = $partner['S_FII']['C_C078']['D_3194'] ?? null;
        if (isset($partner['S_FII']) && trim((string)$partnerIban) === '') {
            unset($partnerRef['S_FII']);
        }

        foreach ($partner['G_SG3'] ?? [] as $refKey => $ref) {
            if (trim((string)($ref['S_RFF']['C_C506']['D_1154'] ?? '')) === '') {
                unset($partnerRef['G_SG3'][$refKey]);
            }
        }
        if (isset($partnerRef['G_SG3']) && empty($partnerRef['G_SG3'])) {
            unset($partnerRef['G_SG3']);
        }
        unset($partnerRef);
    }

    ////////////////////////////////////////////////////////////////////////////////////////////
    // ITEMS
    $tax_spec = [];
    $total_wo_discount = 0;
    $total_base = 0;
    $total_tax = 0;
    if ($invoice->documents_counter->direction == 'issued') {
        if (!empty($invoice->invoices_items)) {
            $j = 1;
            $tax_spec = [];
            $total_tax = $total_base = 0;
            foreach ($invoice->invoices_items as $item) {
                $em = '';
                switch ($item->unit) {
                    case 'cm':
                        $em = 'CMT';
                        break;
                    case 'dan':
                        $em = 'DAY';
                        break;
                    case 'g':
                        $em = 'GRM';
                        break;
                    case 'ura':
                    case 'ur':
                        $em = 'HUR';
                        break;
                    case 'kg':
                        $em = 'KGM';
                        break;
                    case 'km':
                        $em = 'KTM';
                        break;
                    case 'l':
                        $em = 'LTR';
                        break;
                    case 'mg':
                        $em = 'MGM';
                        break;
                    case 'min':
                        $em = 'MIN';
                        break;
                    case 'mm':
                        $em = 'MMT';
                        break;
                    case 'mes':
                        $em = 'MON';
                        break;
                    case 'm':
                        $em = 'MTR';
                        break;
                    case 'm²':
                    case 'm2':
                        $em = 'MTK';
                        break;
                    case 'm³':
                    case 'm3':
                        $em = 'MTQ';
                        break;
                    default:
                        $em = 'C62'; // unit
                }

                $line = [
                    'S_LIN' => [
                        'D_1082' => $j, // številka vrstice
                    ],
                    'S_IMD' => [
                        'D_7077' => 'F',
                        'C_C272' => '',
                        'C_C273' => [
                            'D_7008' => $item->descript,
                        ],
                    ],
                    'S_QTY' => [
                        'C_C186' => [
                            'D_6063' => '47', // documentd qty
                            'D_6060' => (string)$item->qty,
                            'D_6411' => $em,
                        ],
                    ],
                    'G_SG27' => [
                        0 => ['S_MOA' => [
                            'C_C516' => [
                                'D_5025' => '203', // line item amount
                                'D_5004' => $this->Number->format($item->net_total, ['pattern' => '##0.00', 'locale' => 'en-US']),
                            ],
                        ]],
                        1 => ['S_MOA' => [
                            'C_C516' => [
                                'D_5025' => '38', // document item amount
                                // ZnesekPostavke :: (cena*količina*znesekpopusta)* (1+davčnastopnja)
                                'D_5004' => $this->Number->format($item->total, ['pattern' => '##0.00', 'locale' => 'en-US']),
                            ],
                        ]],
                    ],
                    'G_SG29' => [
                        0 => [
                            'S_PRI' => [
                                'C_C509' => [
                                    'D_5125' => 'AAA',
                                    'D_5118' => number_format($item->price * (1 - $item->discount / 100), 8, '.', ''),
                                ],
                            ],
                        ],
                        1 => [
                            'S_PRI' => [
                                'C_C509' => [
                                    'D_5125' => 'AAB',
                                    'D_5118' => (string)$item->price,
                                ],
                            ],
                        ],
                    ],
                    // taxes
                    'G_SG34' => [
                        'S_TAX' => [
                            'D_5283' => '7', // tax
                            'C_C241' => [
                                'D_5153' => 'VAT',
                            ],
                            'C_C243' => [
                                'D_5278' => $this->Number->format((float)$item->vat_percent, ['pattern' => '##0.00', 'locale' => 'en-US']),
                            ],
                            'D_5305' => 'S', // S = standard. Z = zero, E = exempt, AE = reverse charge
                        ],
                    ],
                ];

                if ($reverse) {
                    $base = number_format($item->net_total, 2, '.', '');
                    $line['G_SG27'] = ['S_MOA' => ['C_C516' => ['D_5025' => '203', 'D_5004' => $base]]];
                    $line['G_SG34']['S_TAX']['C_C243']['D_5278'] = '0';
                    $line['G_SG34']['S_TAX']['D_5305'] = 'AE';
                    $line['G_SG34']['S_MOA'] = ['C_C516' => ['D_5025' => '125', 'D_5004' => $base]];
                }
                $transformed['Invoice']['M_INVOIC'][$i]['G_SG26'][] = $line;

                if (!$reverse) {
                    $key = (string)$item->vat_id;
                    $tax_spec[$key] ??= ['base' => 0, 'amount' => 0, 'percent' => $item->vat_percent];
                    $tax_spec[$key]['base'] += $item->net_total;
                    $tax_spec[$key]['amount'] += $item->tax_total;
                    $total_wo_discount += $item->items_total;
                    $total_base += $item->net_total;
                    $total_tax += $item->tax_total;
                }

                $j++;
            }
        }
    }

    if (!$reverse && $invoice->documents_counter->direction === 'received') {
        foreach ($invoice->invoices_taxes ?? [] as $tax) {
            $base = (float)$tax->base;
            $percent = (float)$tax->vat_percent;
            $amount = round($base * $percent / 100, 2);
            $tax_spec[] = compact('base', 'percent', 'amount');
            $total_base += $base;
            $total_tax += $amount;
        }
        if (!$tax_spec) {
            $total_base = (float)$invoice->net_total;
            $total_tax = (float)$invoice->total - $total_base;
        }
        $total_wo_discount = $total_base;
    }

    if ($reverse) {
        // e-SLOG 2.0: one zero-rated VAT/AE group, then OTH per actual domestic rate.
        $breakdown = $invoice->reverseChargeBreakdown();
        $total_base = $total_wo_discount = array_sum(array_column($breakdown, 'base'));
        $total_tax = 0;
        $tax_spec = [['percent' => 0, 'amount' => 0, 'base' => $total_base]];
        foreach ($breakdown as $group) {
            $tax_spec[] = ['type' => 'OTH'] + $group;
        }
    }

    $gross = $invoice->documents_counter->direction === 'received' && !$reverse && $invoice->total !== null
        ? (float)$invoice->total : round($total_base + $total_tax, 2);
    $due = $invoice->outstanding($gross);
    $transformed['Invoice']['M_INVOIC'][$i]['G_SG50'] = [
        0 => [
            'S_MOA' => [
                'C_C516' => [
                    // Total line items amount
                    'D_5025' => '79', // VrstaZneska = 79 :: vsota vrednosti (cena * količina) postavk brez popustov
                    'D_5004' => $this->Number->format($total_wo_discount, ['pattern' => '##0.00', 'locale' => 'en-US']),
                ],
            ],
        ],
        1 => [
            'S_MOA' => [
                'C_C516' => [
                    // Amount excluding Value Added Tax (VAT)
                    'D_5025' => '389',
                    'D_5004' => $this->Number->format($total_base, ['pattern' => '##0.00', 'locale' => 'en-US']),
                ],
            ],
        ],
        2 => [
            'S_MOA' => [
                'C_C516' => [
                    // Total amount including Value Added Tax (VAT)
                    'D_5025' => '388',
                    'D_5004' => $this->Number->format($gross, ['pattern' => '##0.00', 'locale' => 'en-US']),
                ],
            ],
        ],
        3 => [
            'S_MOA' => [
                'C_C516' => [
                    // Amount due/amount payable
                    'D_5025' => '9',
                    'D_5004' => $this->Number->format($due, ['pattern' => '##0.00', 'locale' => 'en-US']),
                ],
            ],
        ],
        4 => [
            'S_MOA' => [
                'C_C516' => [
                    // Total allowances
                    'D_5025' => '260',
                    'D_5004' => $this->Number->format(0, ['pattern' => '##0.00', 'locale' => 'en-US']),
                ],
            ],
        ],
        5 => [
            'S_MOA' => [
                'C_C516' => [
                    // VAT, 2nd value
                    'D_5025' => '2',
                    'D_5004' => $this->Number->format($total_tax, ['pattern' => '##0.00', 'locale' => 'en-US']),
                ],
            ],
        ],
        6 => [
            'S_MOA' => [
                'C_C516' => [
                    // Message total duty/tax/fee amount
                    'D_5025' => '176', // VrstaZneska = 176 :: vsota zneskov DDV
                    'D_5004' => $this->Number->format($total_tax, ['pattern' => '##0.00', 'locale' => 'en-US']),
                ],
            ],
        ],
    ];

    if ($gross > $due && (int)$invoice->pmt_kind !== 3) {
        $transformed['Invoice']['M_INVOIC'][$i]['G_SG50'][] = ['S_MOA' => ['C_C516' => [
            'D_5025' => '113', 'D_5004' => number_format($gross - $due, 2, '.', ''),
        ]]];
    }
    $transformed['Invoice']['M_INVOIC'][$i]['G_SG52'] = [];

    if (isset($tax_spec)) {
        foreach ($tax_spec as $vat_data) {
            $summary = [
                'S_TAX' => [
                    'D_5283' => '7',
                    'C_C241' => [
                        'D_5153' => $vat_data['type'] ?? 'VAT',
                    ],
                    'C_C243' => [
                        'D_5278' => $this->Number->format($vat_data['percent'], ['pattern' => '##0.0', 'locale' => 'en-US']),
                    ],
                    'D_5305' => $reverse ? 'AE' : 'S',
                ],
                'S_MOA' => [
                    0 => [
                        'C_C516' => [
                            'D_5025' => '125',
                            'D_5004' => $this->Number->format($vat_data['base'], ['pattern' => '##0.00', 'locale' => 'en-US']),
                        ],
                    ],
                    1 => [
                        'C_C516' => [
                            'D_5025' => '124',
                            'D_5004' => $this->Number->format($vat_data['amount'], ['pattern' => '##0.00', 'locale' => 'en-US']),
                        ],
                    ],
                ],
            ];
            if (isset($vat_data['type'])) {
                unset($summary['S_TAX']['D_5305']);
            }
            $transformed['Invoice']['M_INVOIC'][$i]['G_SG52'][] = $summary;
        }
    }
}// foreach document

$XmlObject = Xml::fromArray($transformed, ['format' => 'tags', 'return' => 'domdocument', 'pretty' => true]);

echo $XmlObject->saveXML();
