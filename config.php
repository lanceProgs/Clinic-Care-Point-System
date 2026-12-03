<?php
declare(strict_types=1);
// Update these values to match your XAMPP MySQL configuration.
const DB_HOST = '127.0.0.1';
const DB_NAME = 'barangay_clinic';
const DB_USER = 'root';
const DB_PASS = '';
const APP_NAME = 'Barangay Health Clinic';
const APP_BASE_URL = 'http://localhost/barangay_clinic';
const MAIL_FROM = 'no-reply@barangay-clinic.local';
date_default_timezone_set('Asia/Manila');

function db(): PDO
{
    static $pdo;
    if (!$pdo) {
        $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }
    return $pdo;
}
