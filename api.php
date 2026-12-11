<?php
/*
 * КП-8: Безпека PHP-застосунків — пошук і усунення типових вразливостей
 * Варіант №11 (Система обліку студентів/оцінок) | Студент: Сардаковський Д. О., ІК-44
 *
 * Реалізований захист поверх оптимізованого API з КП-7:
 * - SQLi: виключно підготовлені запити PDO (ATTR_EMULATE_PREPARES => false) + екранування LIKE;
 * - XSS: JSON-заголовок API + htmlspecialchars(..., ENT_QUOTES, 'UTF-8') і textContent в UI;
 * - CSRF: сесійний csrf_token (random_bytes + hash_equals) на всіх POST-мутаціях (403 при збої);
 * - Права доступу (Вар. 11): зміна, масове оновлення оцінок (bulk_update) та видалення лише для teacher (403);
 * - Безпека форм і помилок: заборона GET-мутацій (405), сувора перевірка типів (400), error_log() замість сирого PDOException.
 */

// Позначаємо запит як API, щоб db.php у разі помилки повернув JSON (500)
define('IS_API_REQUEST', true);

// Вимикаємо HTML-вивід помилок PHP (Крок 6 методички)
error_reporting(E_ALL);
ini_set('display_errors', '0');

header('Content-Type: application/json; charset=utf-8');

$start = microtime(true);

require_once __DIR__ . '/security.php';
initSecuritySession();

require_once __DIR__ . '/handlers.php';
$pdo = require __DIR__ . '/db.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// Перевіряємо типи URL-параметрів (захист від ?resource[]=1, ?action[]=1, ?group_name[]=1)
if (isset($_GET['resource']) && !is_string($_GET['resource'])) {
    sendError('Параметр resource має бути рядком.', 400);
}
if (isset($_GET['action']) && !is_string($_GET['action'])) {
    sendError('Параметр action має бути рядком.', 400);
}
if (isset($_GET['group_name']) && !is_string($_GET['group_name'])) {
    sendError('Параметр group_name має бути рядком.', 400);
}
if (isset($_GET['q']) && !is_string($_GET['q'])) {
    sendError('Параметр пошуку q має бути рядком.', 400);
}

$resource = trim($_GET['resource'] ?? '');
$action = trim($_GET['action'] ?? '');
$id = $_GET['id'] ?? null;

// Маршрут авторизації й отримання CSRF-токена (зручно для AJAX та тестування через curl)
if ($resource === 'auth') {
    if ($method === 'GET' && $action === '') {
        $user = getCurrentUser();
        sendSuccess([
            'authenticated' => $user !== null,
            'user' => $user,
            'csrf_token' => getCsrfToken(),
        ], 200);
    }

    if ($method === 'POST' && $action === 'login') {
        $input = getRequestData();
        requireApiCsrf($input);

        $username = is_string($input['username'] ?? null) ? trim($input['username']) : '';
        $password = is_string($input['password'] ?? null) ? $input['password'] : '';

        if ($username === '' || $password === '') {
            sendError('Введіть логін і пароль.', 400);
        }

        if (!attemptLogin($username, $password)) {
            sendError('Невірний логін або пароль.', 401);
        }

        sendSuccess([
            'authenticated' => true,
            'user' => getCurrentUser(),
            'csrf_token' => getCsrfToken(),
        ], 200);
    }

    if ($method === 'POST' && $action === 'logout') {
        $input = getRequestData();
        requireApiCsrf($input);
        logoutUser();

        sendSuccess([
            'authenticated' => false,
            'user' => null,
            'csrf_token' => getCsrfToken(),
        ], 200);
    }

    header('Allow: GET, POST');
    sendError('Непідтримуваний метод або дія для ресурсу auth.', 405);
}

if ($resource !== 'students') {
    sendError('Невідомий ресурс.', 404);
}

if ($method !== 'GET' && $method !== 'POST') {
    header('Allow: GET, POST');
    sendError("Метод {$method} не підтримується для ресурсу students.", 405);
}

// Маршрутизація ресурсу students
if ($method === 'GET') {
    if ($action === 'top') {
        $result = getTopStudent($pdo);
    } elseif ($action !== '') {
        // Крок 5 методички: блокуємо будь-які зміни чи видалення через GET
        header('Allow: POST');
        sendError('Метод GET не підтримується для цієї дії. Використовуйте POST.', 405);
    } elseif ($id === null) {
        if (isset($_GET['q'])) {
            $searchQuery = trim($_GET['q']);
            if (mb_strlen($searchQuery, 'UTF-8') > 30) {
                sendError('Параметр пошуку q не може перевищувати 30 символів.', 400);
            }
            $result = listStudents($pdo, $searchQuery, true);
        } else {
            $groupFilter = isset($_GET['group_name']) ? trim($_GET['group_name']) : null;
            if ($groupFilter !== null && mb_strlen($groupFilter, 'UTF-8') > 30) {
                sendError('Параметр group_name не може перевищувати 30 символів.', 400);
            }
            $result = listStudents($pdo, $groupFilter, false);
        }
    } else {
        $result = getStudent($pdo, $id);
    }
} else {
    if ($action === '') {
        $result = createStudent($pdo);
    } elseif ($action === 'top') {
        $result = getTopStudent($pdo);
    } elseif ($action === 'update') {
        $result = updateStudentGrade($pdo, $id);
    } elseif ($action === 'delete') {
        $result = deleteStudent($pdo, $id);
    } elseif ($action === 'bulk_update') {
        $result = bulkUpdateGrades($pdo);
    } else {
        sendError('Невідоме значення параметра action.', 400);
    }
}

// Збережені з КП-7 метрики продуктивності у лог і службові HTTP-заголовки
$elapsed = (microtime(true) - $start) * 1000;
$peakMemory = memory_get_peak_usage(true) / 1024 / 1024;
$queryCount = getSqlQueryCount();
$cacheState = getCacheStatus();

error_log(sprintf(
    '[%s %s] Час: %.2f мс, пам\'ять: %.2f МБ, SQL-запитів: %d, кеш: %s',
    $method,
    $_SERVER['REQUEST_URI'] ?? '',
    $elapsed,
    $peakMemory,
    $queryCount,
    $cacheState
));

header('X-Exec-Time-Ms: ' . number_format($elapsed, 2, '.', ''));
header('X-Peak-Memory-MB: ' . number_format($peakMemory, 2, '.', ''));
header('X-SQL-Queries: ' . $queryCount);
header('X-Cache: ' . $cacheState);

sendSuccess($result['data'], $result['status']);
