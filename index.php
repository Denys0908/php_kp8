<?php

// Вимикаємо показ сирих PHP-помилок користувачу (Крок 6 методички)
error_reporting(E_ALL);
ini_set('display_errors', '0');

require_once __DIR__ . '/security.php';
initSecuritySession();

require_once __DIR__ . '/handlers.php';
$pdo = require __DIR__ . '/db.php';

$projectTitle = 'КП-8: Безпека PHP-застосунку — Облік студентів і оцінок (Варіант 11)';

// Зчитуємо разове повідомлення після редиректу (PRG)
$flashMessage = null;
if (isset($_SESSION['flash']) && is_array($_SESSION['flash'])) {
    $flashMessage = $_SESSION['flash'];
    unset($_SESSION['flash']);
}

$authError = '';
$pageError = '';

// Обробка POST-форм авторизації (вхід / вихід) із обов'язковою перевіркою CSRF-токена
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $providedToken = is_string($_POST['csrf_token'] ?? null) ? trim($_POST['csrf_token']) : '';
    if (!isValidCsrfToken($providedToken)) {
        http_response_code(403);
        header('Content-Type: text/html; charset=utf-8');
        die('403 Forbidden: Недійсний CSRF-токен.');
    }

    $authAction = is_string($_POST['auth_action'] ?? null) ? trim($_POST['auth_action']) : '';

    if ($authAction === 'login') {
        $username = is_string($_POST['username'] ?? null) ? trim($_POST['username']) : '';
        $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';

        if ($username === '' || $password === '') {
            $authError = 'Введіть логін і пароль.';
        } elseif (attemptLogin($username, $password)) {
            $loggedUser = getCurrentUser();
            $_SESSION['flash'] = [
                'type' => 'success',
                'text' => 'Ви успішно увійшли як ' . ($loggedUser['display_name'] ?? $username) . '.',
            ];
            header('Location: index.php');
            exit;
        } else {
            $authError = 'Невірний логін або пароль.';
        }
    } elseif ($authAction === 'logout') {
        logoutUser();
        $_SESSION['flash'] = [
            'type' => 'success',
            'text' => 'Ви вийшли з облікового запису.',
        ];
        header('Location: index.php');
        exit;
    }
}

$currentUser = getCurrentUser();
$isTeacherUser = isTeacher();
$csrfToken = getCsrfToken();

// Безпечне зчитування GET-фільтра за group_name (захист від ?group_name[]=1)
$selectedGroup = '';
if (isset($_GET['group_name'])) {
    if (!is_string($_GET['group_name'])) {
        http_response_code(400);
        $pageError = 'Некоректний параметр фільтрації group_name.';
    } else {
        $selectedGroup = trim($_GET['group_name']);
        if (mb_strlen($selectedGroup, 'UTF-8') > 30) {
            http_response_code(400);
            $pageError = 'Назва групи не може перевищувати 30 символів.';
            $selectedGroup = '';
        }
    }
}

// Завантаження початкових даних із БД (перехоплення PDOException без витоку деталей)
$groups = [];
$students = [];
$bestStudent = null;

try {
    $groups = getGroups($pdo);

    if ($selectedGroup !== '') {
        $stmt = dbExecute(
            $pdo,
            'SELECT id, name, group_name, average_grade
             FROM students
             WHERE group_name = :group_name
             ORDER BY id ASC',
            [':group_name' => $selectedGroup]
        );

        $avgStmt = dbExecute(
            $pdo,
            'SELECT group_name, ROUND(AVG(average_grade), 2) AS avg_grade
             FROM students
             WHERE group_name = :group_name
             GROUP BY group_name',
            [':group_name' => $selectedGroup]
        );
    } else {
        $stmt = dbQuery(
            $pdo,
            'SELECT id, name, group_name, average_grade
             FROM students
             ORDER BY id ASC'
        );

        $avgStmt = dbQuery(
            $pdo,
            'SELECT group_name, ROUND(AVG(average_grade), 2) AS avg_grade
             FROM students
             GROUP BY group_name'
        );
    }

    $students = $stmt->fetchAll();
    $groupAverages = $avgStmt->fetchAll(PDO::FETCH_KEY_PAIR);

    foreach ($students as &$student) {
        $gradeFloat = (float) $student['average_grade'];
        $student['group_average'] = $groupAverages[$student['group_name']] ?? null;
        $student['status'] = getStudentStatus($gradeFloat);
        $student['ects'] = gradeToLetter($gradeFloat);
    }
    unset($student);

    $bestStudent = topStudent($pdo, $selectedGroup !== '' ? $selectedGroup : null);
} catch (PDOException $e) {
    error_log('index.php DB error: ' . $e->getMessage());
    http_response_code(500);
    $pageError = 'Не вдалося завантажити дані студентів із бази даних.';
}
?>
<!DOCTYPE html>
<html lang="uk">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= e($csrfToken) ?>">
    <link rel="icon" href="data:,">
    <title><?= e($projectTitle) ?></title>
    <link rel="stylesheet" href="style.css">
    <script src="script.js" defer></script>
</head>

<body data-is-teacher="<?= $isTeacherUser ? '1' : '0' ?>">
    <div class="container">
        <h1><?= e($projectTitle) ?></h1>

        <!-- Панель авторизації та розмежування прав доступу (Варіант №11) -->
        <section class="card auth-card">
            <div class="auth-header">
                <h2>Контроль доступу та сесія (CSRF + ролі)</h2>
                <?php if ($currentUser !== null): ?>
                    <span class="badge <?= $isTeacherUser ? 'badge-excellent' : 'badge-regular' ?>">
                        <?= e($currentUser['display_name']) ?>
                    </span>
                <?php else: ?>
                    <span class="badge badge-regular">Гість (лише перегляд)</span>
                <?php endif; ?>
            </div>

            <?php if ($flashMessage !== null): ?>
                <div class="alert <?= $flashMessage['type'] === 'error' ? 'alert-error' : 'alert-success' ?>">
                    <?= e($flashMessage['text']) ?>
                </div>
            <?php endif; ?>

            <?php if ($authError !== ''): ?>
                <div class="alert alert-error"><?= e($authError) ?></div>
            <?php endif; ?>

            <?php if ($pageError !== ''): ?>
                <div class="alert alert-error"><?= e($pageError) ?></div>
            <?php endif; ?>

            <?php if ($currentUser === null): ?>
                <form method="post" action="index.php" class="student-form auth-form">
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="auth_action" value="login">

                    <div class="form-group">
                        <label for="username">Логін:</label>
                        <input
                            type="text"
                            id="username"
                            name="username"
                            required
                            maxlength="30"
                            placeholder="teacher або student">
                    </div>

                    <div class="form-group">
                        <label for="password">Пароль:</label>
                        <input
                            type="password"
                            id="password"
                            name="password"
                            required
                            maxlength="50"
                            placeholder="teacher123 / student123">
                    </div>

                    <div class="form-actions">
                        <button type="submit" class="btn btn-primary">Увійти</button>
                    </div>
                </form>
                <p class="hint">
                    Демо-доступи: <code>teacher / teacher123</code> (редагування, масова зміна оцінок, видалення) або
                    <code>student / student123</code> (лише перегляд).
                </p>
            <?php else: ?>
                <div class="auth-logged-bar">
                    <p>
                        Авторизований користувач: <strong><?= e($currentUser['username']) ?></strong>
                        (роль: <code><?= e($currentUser['role']) ?></code>).
                        <?php if (!$isTeacherUser): ?>
                            Зміна оцінок, масове оновлення та видалення заблоковані сервером (<code>403 Forbidden</code>).
                        <?php endif; ?>
                    </p>
                    <form method="post" action="index.php" class="inline-form">
                        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="auth_action" value="logout">
                        <button type="submit" class="btn btn-secondary">Вийти</button>
                    </form>
                </div>
            <?php endif; ?>
        </section>

        <!-- Найкращий студент (кешований topStudent() із КП-7) -->
        <section class="card">
            <h2>Найкращий студент (<code>topStudent()</code>)</h2>
            <p id="topStudentBox">
                <?php if ($bestStudent === null): ?>
                    Дані про найкращого студента відсутні.
                <?php else: ?>
                    <strong><?= e($bestStudent['name']) ?></strong>
                    (група <?= e($bestStudent['group_name']) ?>) —
                    середній бал: <strong><?= e(number_format((float) $bestStudent['average_grade'], 2, '.', '')) ?></strong>
                <?php endif; ?>
            </p>
        </section>

        <?php if ($isTeacherUser): ?>
            <!-- Форма додавання студента (POST + CSRF + роль teacher) -->
            <section class="card">
                <h2>Додати нового студента (<code>POST /api.php?resource=students</code>)</h2>
                <div id="formMessage" class="alert" hidden></div>

                <form id="addForm" method="post" action="api.php?resource=students" class="student-form">
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">

                    <div class="form-group">
                        <label for="name">ПІБ студента:</label>
                        <input
                            type="text"
                            id="name"
                            name="name"
                            required
                            maxlength="150"
                            placeholder="Наприклад: Сидоренко Іван">
                    </div>

                    <div class="form-group">
                        <label for="group_name">Група:</label>
                        <input
                            type="text"
                            id="group_name"
                            name="group_name"
                            required
                            maxlength="30"
                            placeholder="Наприклад: ІК-44">
                    </div>

                    <div class="form-group">
                        <label for="average_grade">Середній бал (0–100):</label>
                        <input
                            type="number"
                            id="average_grade"
                            name="average_grade"
                            required
                            min="0"
                            max="100"
                            step="0.01"
                            placeholder="Наприклад: 92.5">
                    </div>

                    <div class="form-actions">
                        <button type="submit" id="addSubmitBtn" class="btn btn-primary">Додати студента</button>
                    </div>
                </form>
            </section>

            <!-- Варіант №11: захищена масова зміна оцінок групи (POST + CSRF + роль teacher) -->
            <section class="card">
                <h2>Масова зміна оцінок групи (Варіант №11: <code>action=bulk_update</code>)</h2>
                <div id="bulkMessage" class="alert" hidden></div>

                <form id="bulkForm" method="post" action="api.php?resource=students&action=bulk_update" class="student-form">
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">

                    <div class="form-group">
                        <label for="bulkGroup">Навчальна група:</label>
                        <select id="bulkGroup" name="group_name" required>
                            <option value="">-- Оберіть групу --</option>
                            <?php foreach ($groups as $groupOption): ?>
                                <option value="<?= e($groupOption) ?>"><?= e($groupOption) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label for="bulkDelta">Зміна балу (delta від -100 до +100):</label>
                        <input
                            type="number"
                            id="bulkDelta"
                            name="delta"
                            required
                            min="-100"
                            max="100"
                            step="0.5"
                            placeholder="Наприклад: 2.5 або -3">
                    </div>

                    <div class="form-actions">
                        <button type="submit" id="bulkSubmitBtn" class="btn btn-primary">Оновити оцінки групи</button>
                    </div>
                </form>
                <p id="bulkStorageHint" class="hint"></p>
            </section>
        <?php else: ?>
            <section class="card info-card">
                <p>
                    Ви переглядаєте відомість у режимі <strong>лише для читання</strong>.
                    Для додавання студентів, редагування <code>average_grade</code>, масової зміни оцінок і видалення
                    увійдіть під роллю <code>teacher</code>.
                </p>
            </section>
        <?php endif; ?>

        <!-- Фільтр за групою (точний вибір та живий AJAX-пошук) -->
        <section class="card">
            <h2>Фільтр і живий пошук за групою (<code>group_name</code>)</h2>

            <nav class="group-nav" id="groupNav">
                <a href="index.php" data-group="" class="group-link <?= $selectedGroup === '' ? 'active' : '' ?>">Усі групи</a>
                <?php foreach ($groups as $groupOption): ?>
                    <a
                        href="index.php?group_name=<?= urlencode($groupOption) ?>"
                        data-group="<?= e($groupOption) ?>"
                        class="group-link <?= $groupOption === $selectedGroup ? 'active' : '' ?>">
                        <?= e($groupOption) ?>
                    </a>
                <?php endforeach; ?>
            </nav>

            <div class="search-box">
                <label for="search">Живий пошук за частиною назви групи (<code>LIKE</code>):</label>
                <input
                    type="text"
                    id="search"
                    value="<?= e($selectedGroup) ?>"
                    placeholder="Введіть групу, наприклад: ІК-44 або 42"
                    autocomplete="off">
            </div>
        </section>

        <!-- Таблиця студентів (початковий PHP-вивід із e(), динамічні оновлення через textContent) -->
        <section class="card">
            <div class="results-header">
                <h2>Список студентів</h2>
                <span id="loadingIndicator" class="loading-indicator" hidden>Завантаження...</span>
            </div>
            <div id="resultsMessage" class="alert" hidden></div>

            <table id="results" class="students-table">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>ПІБ студента</th>
                        <th>Група</th>
                        <th>Середній бал</th>
                        <th>Середній групи</th>
                        <th>Статус / ЄКТС</th>
                        <?php if ($isTeacherUser): ?>
                            <th>Дії</th>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody id="resultsBody">
                    <?php if (empty($students)): ?>
                        <tr>
                            <td colspan="<?= $isTeacherUser ? 7 : 6 ?>" class="status-cell">
                                Студентів не знайдено.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($students as $student): ?>
                            <?php
                            $gradeFormatted = number_format((float) $student['average_grade'], 2, '.', '');
                            $groupAvgFormatted = $student['group_average'] !== null
                                ? number_format((float) $student['group_average'], 2, '.', '')
                                : '—';
                            $isExcellent = $student['status'] === 'Відмінник';
                            ?>
                            <tr
                                data-id="<?= (int) $student['id'] ?>"
                                data-name="<?= e($student['name']) ?>"
                                data-grade="<?= e($gradeFormatted) ?>"
                                class="<?= $isExcellent ? 'row-excellent' : '' ?>">
                                <td><?= (int) $student['id'] ?></td>
                                <td><?= e($student['name']) ?></td>
                                <td><?= e($student['group_name']) ?></td>
                                <td class="grade-cell"><?= e($gradeFormatted) ?></td>
                                <td><?= e($groupAvgFormatted) ?></td>
                                <td>
                                    <span class="badge <?= $isExcellent ? 'badge-excellent' : 'badge-regular' ?>">
                                        <?= e($student['status']) ?>
                                    </span>
                                    <span class="badge badge-letter"><?= e($student['ects']) ?></span>
                                </td>
                                <?php if ($isTeacherUser): ?>
                                    <td class="actions-cell">
                                        <button type="button" class="btn btn-edit">Редагувати бал</button>
                                        <button type="button" class="btn btn-delete">Видалити</button>
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>

            <p class="summary-bar">
                Показано записів: <strong id="totalCount"><?= count($students) ?></strong>
            </p>
        </section>
    </div>
</body>

</html>