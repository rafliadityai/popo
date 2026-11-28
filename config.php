<?php
// Sesuaikan lalu simpan. Jangan commit file ini ke repository publik.
return [
    'db' => [
        'host' => 'localhost',
        'name' => 'popo',
        'user' => 'root',
        'pass' => '',
    ],
    'sap' => [
        'mode'       => 'demo', // Gunakan 'sap' setelah koneksi Service Layer siap.
        'base_url'   => 'https://192.168.0.10:50000/b1s/v1',
        'company_db' => 'SBO_TEST',
        'username'   => 'manager',
        'password'   => 'ganti-ini',
        'verify_ssl' => false,   // Service Layer biasanya self-signed
        'timeout'    => 30,
    ],
];
