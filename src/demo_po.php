<?php
return [
    'DocEntry' => 900002,
    'DocNum' => 100002,
    'CardCode' => 'DEMO-SUPPLIER',
    'CardName' => 'PT Bintang Motor Parts',
    'DocDate' => date('Y-m-d'),
    'DocumentLines' => [
        [
            'LineNum' => 0,
            'ItemCode' => '01IR17004',
            'ItemDescription' => 'IRC TT 70/90-17 NR69',
            'Quantity' => 500,
            'RemainingOpenQuantity' => 500,
            'WarehouseCode' => 'DEMO-WH',
            'LineStatus' => 'bost_Open',
        ],
        [
            'LineNum' => 1,
            'ItemCode' => '2022004092018',
            'ItemDescription' => 'MCTR 110/70-17 MAXTREME TL',
            'Quantity' => 300,
            'RemainingOpenQuantity' => 300,
            'WarehouseCode' => 'DEMO-WH',
            'LineStatus' => 'bost_Open',
        ],
    ],
];
