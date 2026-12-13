<?php
// Copy this file to db.php and configure your local MySQL credentials.
$DB_HOST = getenv('DENGUE_DB_HOST') ?: '127.0.0.1';
$DB_PORT = getenv('DENGUE_DB_PORT') ?: '3306';
$DB_NAME = getenv('DENGUE_DB_NAME') ?: 'dengue_etl_dw';
$DB_USER = getenv('DENGUE_DB_USER') ?: 'root';
$DB_PASS = getenv('DENGUE_DB_PASS') ?: '';

try {
    $pdo = new PDO(
        "mysql:host={$DB_HOST};port={$DB_PORT};dbname={$DB_NAME};charset=utf8mb4",
        $DB_USER,
        $DB_PASS,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]
    );
} catch (PDOException $e) {
    http_response_code(500);
    die('Database connection failed: ' . htmlspecialchars($e->getMessage()));
}
