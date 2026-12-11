<?php

// Конфігурація файлового кешу для topStudent() (збережено з КП-7, TTL 60 с)
const CACHE_TTL_SECONDS = 60;
const CACHE_FILE_PREFIX = 'php_kp8_top_';

// Стан кешу для поточного HTTP-запиту ('HIT', 'MISS' або 'BYPASS')
$cacheStatus = 'BYPASS';

// Повертає статус кешу поточного запиту для службового заголовка X-Cache
function getCacheStatus(): string
{
    global $cacheStatus;
    return $cacheStatus;
}

// Формує безпечний шлях до файлу кешу в системній тимчасовій директорії
function getCacheFilePath(string $key): string
{
    return sys_get_temp_dir() . DIRECTORY_SEPARATOR . CACHE_FILE_PREFIX . md5($key) . '.json';
}

// Зчитує дані з файлового кешу, якщо файл існує та не прострочений
function cacheGet(string $key, int $ttlSeconds = CACHE_TTL_SECONDS, bool &$found = false): mixed
{
    $file = getCacheFilePath($key);
    $found = false;

    if (is_file($file) && (time() - filemtime($file)) < $ttlSeconds) {
        $raw = file_get_contents($file);
        if ($raw !== false) {
            $decoded = json_decode($raw, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $found = true;
                return $decoded;
            }
        }
    }

    return null;
}

// Зберігає дані у файловий кеш у форматі JSON
function cacheSet(string $key, mixed $value): void
{
    $file = getCacheFilePath($key);
    file_put_contents($file, json_encode($value, JSON_UNESCAPED_UNICODE), LOCK_EX);
}

// Інвалідує (видаляє) усі кеш-файли topStudent() після зміни даних у таблиці
function cacheClear(): void
{
    $pattern = sys_get_temp_dir() . DIRECTORY_SEPARATOR . CACHE_FILE_PREFIX . '*.json';
    $files = glob($pattern);

    if (is_array($files)) {
        foreach ($files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }
}

// Відправляє успішну JSON-відповідь у єдиному форматі КП-6/КП-7
function sendSuccess(mixed $data, int $statusCode = 200): never
{
    http_response_code($statusCode);
    echo json_encode(
        ['success' => true, 'data' => $data],
        JSON_UNESCAPED_UNICODE
    );
    exit;
}

// Відправляє JSON-відповідь із помилкою та відповідним HTTP-кодом
function sendError(string $message, int $statusCode = 400): never
{
    http_response_code($statusCode);
    echo json_encode(
        ['success' => false, 'error' => $message],
        JSON_UNESCAPED_UNICODE
    );
    exit;
}

// Зчитує вхідні дані з JSON-тіла (php://input) або зі звичайного $_POST
function getRequestData(): array
{
    $rawBody = file_get_contents('php://input');

    if ($rawBody !== false && trim($rawBody) !== '') {
        $decoded = json_decode($rawBody, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            return $decoded;
        }

        $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
        if (stripos($contentType, 'application/json') !== false) {
            sendError('Некоректний формат JSON у тілі запиту.', 400);
        }
    }

    return $_POST;
}

// Крок 3 методички: перевірка CSRF-токена для всіх POST-дій, що змінюють дані
function requireApiCsrf(array $input = []): void
{
    $token = getRequestCsrfToken($input);
    if (!isValidCsrfToken($token)) {
        sendError('Недійсний CSRF-токен.', 403);
    }
}

// Варіант №11: перевірка прав викладача перед зміною або видаленням оцінок
function requireApiTeacher(): void
{
    if (!isTeacher()) {
        sendError('Недостатньо прав. Дія дозволена лише авторизованому викладачу.', 403);
    }
}

// Повертає відсортований список усіх унікальних груп (використовується у фільтрах і формах)
function getGroups(PDO $pdo): array
{
    $stmt = dbQuery($pdo, 'SELECT DISTINCT group_name FROM students ORDER BY group_name ASC');
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

// Кешований пошук студента з найвищим середнім балом (TTL 60 с, підготовлений запит)
function topStudent(PDO $pdo, ?string $groupName = null): ?array
{
    global $cacheStatus;

    $cacheKey = ($groupName === null || $groupName === '')
        ? 'all'
        : 'group_' . $groupName;

    $found = false;
    $cached = cacheGet($cacheKey, CACHE_TTL_SECONDS, $found);
    if ($found) {
        $cacheStatus = 'HIT';
        return $cached;
    }

    $cacheStatus = 'MISS';

    if ($groupName === null || $groupName === '') {
        $stmt = dbQuery(
            $pdo,
            'SELECT id, name, group_name, average_grade
             FROM students
             ORDER BY average_grade DESC, id ASC
             LIMIT 1'
        );
    } else {
        $stmt = dbExecute(
            $pdo,
            'SELECT id, name, group_name, average_grade
             FROM students
             WHERE group_name = :group_name
             ORDER BY average_grade DESC, id ASC
             LIMIT 1',
            [':group_name' => $groupName]
        );
    }

    $student = $stmt->fetch();
    $result = $student === false ? null : $student;

    cacheSet($cacheKey, $result);
    return $result;
}

// Список студентів (повний, точний фільтр group_name або живий LIKE-пошук q) без проблеми N+1
function listStudents(PDO $pdo, ?string $groupFilter = null, bool $partialMatch = false): array
{
    try {
        if ($groupFilter !== null && $groupFilter !== '') {
            if ($partialMatch) {
                // Екрануємо спецсимволи LIKE (%, _, \), щоб вони шукалися як звичайний текст
                $likePattern = '%' . addcslashes($groupFilter, '%_\\') . '%';

                $stmt = dbExecute(
                    $pdo,
                    'SELECT id, name, group_name, average_grade
                     FROM students
                     WHERE group_name LIKE :pattern
                     ORDER BY id ASC',
                    [':pattern' => $likePattern]
                );

                $avgStmt = dbExecute(
                    $pdo,
                    'SELECT group_name, ROUND(AVG(average_grade), 2) AS avg_grade
                     FROM students
                     WHERE group_name LIKE :pattern
                     GROUP BY group_name',
                    [':pattern' => $likePattern]
                );
            } else {
                // Точний фільтр використовує індекс idx_students_group_name
                $stmt = dbExecute(
                    $pdo,
                    'SELECT id, name, group_name, average_grade
                     FROM students
                     WHERE group_name = :group_name
                     ORDER BY id ASC',
                    [':group_name' => $groupFilter]
                );

                $avgStmt = dbExecute(
                    $pdo,
                    'SELECT group_name, ROUND(AVG(average_grade), 2) AS avg_grade
                     FROM students
                     WHERE group_name = :group_name
                     GROUP BY group_name',
                    [':group_name' => $groupFilter]
                );
            }
        } else {
            $stmt = dbQuery(
                $pdo,
                'SELECT id, name, group_name, average_grade
                 FROM students
                 ORDER BY id ASC'
            );

            // Один агрегатний запит GROUP BY замість N+1 запитів у циклі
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

        // Для точного фільтра або загального списку беремо кешованого topStudent()
        $best = $partialMatch
            ? topStudent($pdo, null)
            : topStudent($pdo, $groupFilter);

        return [
            'status' => 200,
            'data' => [
                'students' => $students,
                'top_student' => $best,
            ],
        ];
    } catch (PDOException $e) {
        error_log('listStudents error: ' . $e->getMessage());
        sendError('Помилка отримання списку студентів.', 500);
    }
}

// GET /api.php?resource=students&id=N — повертає один запис (200), 400 або 404
function getStudent(PDO $pdo, mixed $rawId): array
{
    $id = is_string($rawId) ? filter_var(trim($rawId), FILTER_VALIDATE_INT) : false;
    if ($id === false || $id <= 0) {
        sendError('Поле id має бути цілим додатним числом.', 400);
    }

    try {
        $stmt = dbExecute(
            $pdo,
            'SELECT id, name, group_name, average_grade
             FROM students
             WHERE id = :id',
            [':id' => $id]
        );
        $student = $stmt->fetch();

        if ($student === false) {
            sendError("Студента з ID {$id} не знайдено.", 404);
        }

        return ['status' => 200, 'data' => $student];
    } catch (PDOException $e) {
        error_log('getStudent error: ' . $e->getMessage());
        sendError('Помилка отримання запису студента.', 500);
    }
}

// POST /api.php?resource=students — додає нового студента (CSRF + роль teacher)
function createStudent(PDO $pdo): array
{
    $input = getRequestData();
    requireApiCsrf($input);
    requireApiTeacher();

    $rawName = $input['name'] ?? null;
    $rawGroup = $input['group_name'] ?? null;
    $gradeInput = $input['average_grade'] ?? null;

    $name = '';
    $groupName = '';
    $errors = [];

    // Сувора серверна валідація типів (захист від масивів на кшталт name[]=x та обходу HTML-форм)
    if (!is_string($rawName)) {
        $errors[] = 'Поле name має бути текстовим рядком.';
    } else {
        $name = trim($rawName);
        if ($name === '') {
            $errors[] = "Поле name є обов'язковим.";
        } elseif (mb_strlen($name, 'UTF-8') > 150) {
            $errors[] = 'Поле name не може перевищувати 150 символів.';
        }
    }

    if (!is_string($rawGroup)) {
        $errors[] = 'Поле group_name має бути текстовим рядком.';
    } else {
        $groupName = trim($rawGroup);
        if ($groupName === '') {
            $errors[] = "Поле group_name є обов'язковим.";
        } elseif (mb_strlen($groupName, 'UTF-8') > 30) {
            $errors[] = 'Поле group_name не може перевищувати 30 символів.';
        }
    }

    $gradeRaw = (is_int($gradeInput) || is_float($gradeInput) || is_string($gradeInput))
        ? trim((string) $gradeInput)
        : '';
    $normalizedGrade = str_replace(',', '.', $gradeRaw);

    if ($normalizedGrade === '') {
        $errors[] = "Поле average_grade є обов'язковим.";
    } elseif (!is_numeric($normalizedGrade) || (float) $normalizedGrade < 0 || (float) $normalizedGrade > 100) {
        $errors[] = 'Поле average_grade має бути числом у межах від 0 до 100.';
    }

    if (!empty($errors)) {
        sendError(implode(' ', $errors), 400);
    }

    try {
        dbExecute(
            $pdo,
            'INSERT INTO students (name, group_name, average_grade)
             VALUES (:name, :group_name, :average_grade)',
            [
                ':name' => $name,
                ':group_name' => $groupName,
                ':average_grade' => round((float) $normalizedGrade, 2),
            ]
        );

        cacheClear();

        $newId = (int) $pdo->lastInsertId();
        $selectStmt = dbExecute(
            $pdo,
            'SELECT id, name, group_name, average_grade
             FROM students
             WHERE id = :id',
            [':id' => $newId]
        );

        return ['status' => 201, 'data' => $selectStmt->fetch()];
    } catch (PDOException $e) {
        error_log('createStudent error: ' . $e->getMessage());
        sendError('Помилка збереження студента в базі даних.', 500);
    }
}

// POST /api.php?resource=students&action=update&id=N — зміна average_grade (CSRF + роль teacher)
function updateStudentGrade(PDO $pdo, mixed $rawId): array
{
    $input = getRequestData();
    requireApiCsrf($input);
    requireApiTeacher();

    $idSource = $rawId ?? ($input['id'] ?? null);
    $id = (is_int($idSource) || is_string($idSource))
        ? filter_var(trim((string) $idSource), FILTER_VALIDATE_INT)
        : false;

    if ($id === false || $id <= 0) {
        sendError('Поле id має бути цілим додатним числом.', 400);
    }

    $gradeInput = $input['average_grade'] ?? null;
    $gradeRaw = (is_int($gradeInput) || is_float($gradeInput) || is_string($gradeInput))
        ? trim((string) $gradeInput)
        : '';
    $normalizedGrade = str_replace(',', '.', $gradeRaw);

    if ($normalizedGrade === '' || !is_numeric($normalizedGrade) || (float) $normalizedGrade < 0 || (float) $normalizedGrade > 100) {
        sendError('Поле average_grade має бути числом у межах від 0 до 100.', 400);
    }

    try {
        $checkStmt = dbExecute(
            $pdo,
            'SELECT id FROM students WHERE id = :id',
            [':id' => $id]
        );
        if ($checkStmt->fetch() === false) {
            sendError("Студента з ID {$id} не знайдено.", 404);
        }

        dbExecute(
            $pdo,
            'UPDATE students SET average_grade = :average_grade WHERE id = :id',
            [
                ':average_grade' => round((float) $normalizedGrade, 2),
                ':id' => $id,
            ]
        );

        cacheClear();

        $selectStmt = dbExecute(
            $pdo,
            'SELECT id, name, group_name, average_grade FROM students WHERE id = :id',
            [':id' => $id]
        );

        return ['status' => 200, 'data' => $selectStmt->fetch()];
    } catch (PDOException $e) {
        error_log('updateStudentGrade error: ' . $e->getMessage());
        sendError('Помилка оновлення оцінки студента.', 500);
    }
}

// POST /api.php?resource=students&action=delete&id=N — видалення лише через POST (CSRF + роль teacher)
function deleteStudent(PDO $pdo, mixed $rawId): array
{
    $input = getRequestData();
    requireApiCsrf($input);
    requireApiTeacher();

    $idSource = $rawId ?? ($input['id'] ?? null);
    $id = (is_int($idSource) || is_string($idSource))
        ? filter_var(trim((string) $idSource), FILTER_VALIDATE_INT)
        : false;

    if ($id === false || $id <= 0) {
        sendError('Поле id має бути цілим додатним числом.', 400);
    }

    try {
        $checkStmt = dbExecute(
            $pdo,
            'SELECT id, name FROM students WHERE id = :id',
            [':id' => $id]
        );
        $student = $checkStmt->fetch();

        if ($student === false) {
            sendError("Студента з ID {$id} не знайдено.", 404);
        }

        dbExecute(
            $pdo,
            'DELETE FROM students WHERE id = :id',
            [':id' => $id]
        );

        cacheClear();

        return [
            'status' => 200,
            'data' => [
                'deleted_id' => $id,
                'name' => $student['name'],
            ],
        ];
    } catch (PDOException $e) {
        error_log('deleteStudent error: ' . $e->getMessage());
        sendError('Помилка видалення запису студента.', 500);
    }
}

// Варіант №11: POST /api.php?resource=students&action=bulk_update — масова зміна оцінок групи (CSRF + роль teacher)
function bulkUpdateGrades(PDO $pdo): array
{
    $input = getRequestData();
    requireApiCsrf($input);
    requireApiTeacher();

    $rawGroup = $input['group_name'] ?? null;
    $deltaInput = $input['delta'] ?? null;

    $groupName = '';
    $errors = [];

    if (!is_string($rawGroup)) {
        $errors[] = 'Поле group_name має бути текстовим рядком.';
    } else {
        $groupName = trim($rawGroup);
        if ($groupName === '') {
            $errors[] = "Поле group_name є обов'язковим.";
        } elseif (mb_strlen($groupName, 'UTF-8') > 30) {
            $errors[] = 'Поле group_name не може перевищувати 30 символів.';
        }
    }

    $deltaRaw = (is_int($deltaInput) || is_float($deltaInput) || is_string($deltaInput))
        ? trim((string) $deltaInput)
        : '';
    $normalizedDelta = str_replace(',', '.', $deltaRaw);
    $deltaValue = 0.0;

    if ($normalizedDelta === '' || !is_numeric($normalizedDelta)) {
        $errors[] = 'Поле delta має бути числом у межах від -100 до 100.';
    } else {
        $deltaValue = round((float) $normalizedDelta, 2);
        if ($deltaValue < -100 || $deltaValue > 100 || $deltaValue == 0.0) {
            $errors[] = 'Поле delta має бути ненульовим числом у межах від -100 до 100.';
        }
    }

    if (!empty($errors)) {
        sendError(implode(' ', $errors), 400);
    }

    try {
        $countStmt = dbExecute(
            $pdo,
            'SELECT COUNT(*) FROM students WHERE group_name = :group_name',
            [':group_name' => $groupName]
        );
        $totalInGroup = (int) $countStmt->fetchColumn();

        if ($totalInGroup === 0) {
            sendError("Студентів у групі «{$groupName}» не знайдено.", 404);
        }

        // Обмежуємо результат діапазоном 0..100, щоб не порушити CHECK constraint
        $updateStmt = dbExecute(
            $pdo,
            'UPDATE students
             SET average_grade = LEAST(100.00, GREATEST(0.00, ROUND(average_grade + CAST(:delta AS DECIMAL(6, 2)), 2)))
             WHERE group_name = :group_name',
            [
                ':delta' => number_format($deltaValue, 2, '.', ''),
                ':group_name' => $groupName,
            ]
        );

        cacheClear();

        return [
            'status' => 200,
            'data' => [
                'group_name' => $groupName,
                'delta' => $deltaValue,
                'students_in_group' => $totalInGroup,
                'updated_rows' => $updateStmt->rowCount(),
            ],
        ];
    } catch (PDOException $e) {
        error_log('bulkUpdateGrades error: ' . $e->getMessage());
        sendError('Помилка масового оновлення оцінок групи.', 500);
    }
}

// GET або POST /api.php?resource=students&action=top — найкращий студент (загалом або в групі)
function getTopStudent(PDO $pdo): array
{
    $input = getRequestData();
    $rawGroup = $input['group_name'] ?? $_GET['group_name'] ?? null;

    if ($rawGroup !== null && !is_string($rawGroup)) {
        sendError('Поле group_name має бути рядком.', 400);
    }

    $groupName = $rawGroup !== null ? trim($rawGroup) : '';
    if (mb_strlen($groupName, 'UTF-8') > 30) {
        sendError('Поле group_name не може перевищувати 30 символів.', 400);
    }

    try {
        $best = topStudent($pdo, $groupName !== '' ? $groupName : null);

        if ($best === null) {
            $msg = $groupName !== ''
                ? "Студентів у групі «{$groupName}» не знайдено."
                : 'У таблиці немає жодного студента.';
            sendError($msg, 404);
        }

        return ['status' => 200, 'data' => $best];
    } catch (PDOException $e) {
        error_log('getTopStudent error: ' . $e->getMessage());
        sendError('Помилка пошуку найкращого студента.', 500);
    }
}
