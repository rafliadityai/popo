<?php
$items = require __DIR__ . '/demo_items.php';
$lines = [];

foreach ($items as $lineNum => $item) {
    $lines[] = [
        'LineNum' => $lineNum,
        'ItemCode' => $item['code'],
        'ItemDescription' => $item['description'],
        'Quantity' => 1,
        'RemainingOpenQuantity' => 1,
        'WarehouseCode' => 'DEMO-WH',
        'LineStatus' => 'bost_Open',
    ];
}

return [
    'DocEntry' => 900001,
    'DocNum' => 100001,
    'CardCode' => 'DEMO-SUPPLIER',
    'CardName' => 'Supplier Demo',
    'DocDate' => date('Y-m-d'),
    'DocumentLines' => $lines,
];
