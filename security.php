<?php

// Конфігураційний блок навчальних облікових записів для розмежування прав доступу (Варіант №11)
// У реальному продакшен-застосунку облікові записи зберігаються в БД із password_hash() / password_verify()
$demoUsers = [
    'teacher' => [
        'password' => 'teacher123',
        'role' => 'teacher',
        'display_name' => 'Викладач (повні права)',
    ],
    'student' => [
        'password' => 'student123',
        'role' => 'student',
        'display_name' => 'Студент (лише перегляд)',
    ],
];

// Безпечний запуск сесії (cookie з httponly та SameSite=Lax) та генерація CSRF-токена
function initSecuritySession(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }

    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
}

// Повертає поточний CSRF-токен сесії
function getCsrfToken(): string
{
    return is_string($_SESSION['csrf_token'] ?? null) ? $_SESSION['csrf_token'] : '';
}

// Дістає CSRF-токен із заголовка X-CSRF-Token, тіла запиту (JSON) або $_POST
function getRequestCsrfToken(array $input = []): string
{
    $headerToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
    if (is_string($headerToken) && trim($headerToken) !== '') {
        return trim($headerToken);
    }

    if (isset($input['csrf_token']) && is_string($input['csrf_token'])) {
        return trim($input['csrf_token']);
    }

    if (isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])) {
        return trim($_POST['csrf_token']);
    }

    return '';
}

// Крок 3 методички: безпечне порівняння CSRF-токена через hash_equals()
function isValidCsrfToken(string $providedToken): bool
{
    $sessionToken = getCsrfToken();
    if ($sessionToken === '' || $providedToken === '') {
        return false;
    }

    return hash_equals($sessionToken, $providedToken);
}

// Вхід користувача за логіном і паролем із оновленням ID сесії та CSRF-токена
function attemptLogin(string $username, string $password): bool
{
    global $demoUsers;

    $login = trim($username);
    if (!isset($demoUsers[$login])) {
        return false;
    }

    if (!hash_equals($demoUsers[$login]['password'], $password)) {
        return false;
    }

    // Захист від фіксації сесії після успішного входу
    session_regenerate_id(true);

    $_SESSION['user'] = [
        'username' => $login,
        'role' => $demoUsers[$login]['role'],
        'display_name' => $demoUsers[$login]['display_name'],
    ];

    // Оновлюємо CSRF-токен після зміни рівня привілеїв
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

    return true;
}

// Завершення сесії користувача (вихід)
function logoutUser(): void
{
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 3600,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }

    session_destroy();

    // Відкриваємо нову порожню сесію з новим CSRF-токеном для форми входу
    session_start();
    session_regenerate_id(true);
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Повертає дані поточного авторизованого користувача або null для гостя
function getCurrentUser(): ?array
{
    return isset($_SESSION['user']) && is_array($_SESSION['user']) ? $_SESSION['user'] : null;
}

// Варіант №11: перевірка прав викладача для зміни та масового оновлення оцінок
function isTeacher(): bool
{
    $user = getCurrentUser();
    return $user !== null && ($user['role'] ?? '') === 'teacher';
}

// Крок 2 методички: універсальне екранування HTML-виводу (захист від XSS)
function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

// Визначення статусу студента (перенесено з КП-1 / КП-2)
function getStudentStatus(float $avgGrade): string
{
    if ($avgGrade >= 90) {
        return 'Відмінник';
    } elseif ($avgGrade >= 75) {
        return 'Добре';
    } elseif ($avgGrade >= 60) {
        return 'Задовільно';
    }

    return 'Незадовільно';
}

// Переведення балу в літерну шкалу ЄКТС (перенесено з КП-3)
function gradeToLetter(float $grade): string
{
    if ($grade < 0 || $grade > 100) {
        return 'Н/Д';
    }

    if ($grade >= 90) {
        return 'A';
    } elseif ($grade >= 82) {
        return 'B';
    } elseif ($grade >= 74) {
        return 'C';
    } elseif ($grade >= 64) {
        return 'D';
    } elseif ($grade >= 60) {
        return 'E';
    }

    return 'F';
}
