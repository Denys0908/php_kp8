<?php

// Вимикаємо вивід сирих PHP-помилок у браузер (Крок 6 методички)
error_reporting(E_ALL);
ini_set('display_errors', '0');

// Параметри підключення до MySQL (конфігураційний блок)
$dbHost = '127.0.0.1';
$dbPort = '3306';
$dbName = 'practicum8';
$dbUser = 'root';
$dbPass = '';
$dbCharset = 'utf8mb4';

$dsn = "mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset={$dbCharset}";

// Опції PDO: нативні підготовлені запити (EMULATE_PREPARES => false) для надійного захисту від SQLi
$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
];

// Лічильник виконаних SQL-запитів за один HTTP-виклик (збережено з КП-7)
$sqlQueryCount = 0;

// Виконує статичний SQL-запит без зовнішніх параметрів і збільшує лічильник
function dbQuery(PDO $pdo, string $sql): PDOStatement
{
    global $sqlQueryCount;
    $sqlQueryCount++;
    return $pdo->query($sql);
}

// Виконує підготовлений SQL-запит із параметрами (prepare + execute) і збільшує лічильник
function dbExecute(PDO $pdo, string $sql, array $params = []): PDOStatement
{
    global $sqlQueryCount;
    $sqlQueryCount++;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

// Повертає кількість SQL-запитів, виконаних під час поточного запиту
function getSqlQueryCount(): int
{
    global $sqlQueryCount;
    return $sqlQueryCount;
}

// Підключення до БД: деталі PDOException пишуться лише в error_log(), клієнт бачить загальну помилку 500
try {
    $pdo = new PDO($dsn, $dbUser, $dbPass, $options);
} catch (PDOException $e) {
    error_log('DB connection error: ' . $e->getMessage());
    http_response_code(500);

    if (defined('IS_API_REQUEST') && IS_API_REQUEST === true) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(
            ['success' => false, 'error' => 'Помилка підключення до бази даних.'],
            JSON_UNESCAPED_UNICODE
        );
    } else {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html lang="uk"><head><meta charset="UTF-8"><title>Помилка сервера</title></head><body>';
        echo '<h1>Помилка підключення до бази даних</h1>';
        echo '<p>Не вдалося підключитися до бази даних. Спробуйте пізніше.</p>';
        echo '</body></html>';
    }
    exit;
}

return $pdo;
