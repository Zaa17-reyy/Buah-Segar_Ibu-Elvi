<?php
// Konfigurasi lokal. Isi sesuai MySQL XAMPP dan akun Midtrans Sandbox.
return [
  'db' => [
    'host' => '127.0.0.1',
    'port' => 3306,
    'name' => 'buah_segar_elvi',
    'user' => 'root',
    'pass' => '',
    'charset' => 'utf8mb4',
  ],
  'midtrans' => [
    'server_key' => 'SB-Mid-server-4ztojzmVx5OUdfmY_sbrERPW',
    'client_key' => 'Mid-client-GaTCVUS9FD3K09wg',
    'is_production' => false,
  ],
];
