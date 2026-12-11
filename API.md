# Контракт API: Система обліку студентів та оцінок (КП-8, Варіант №11)

**Базова адреса:** `http://127.0.0.1:8000/api.php`  
**Формат обміну даними:** JSON (`Content-Type: application/json; charset=utf-8`)  
**Ресурси:** `resource=auth`, `resource=students` (`id`, `name`, `group_name`, `average_grade`)

## Безпека запитів та сесія

- Сесійний cookie (`PHPSESSID`) встановлюється з прапорцями `HttpOnly` та `SameSite=Lax`.
- Усі `POST`-запити, що змінюють дані або стан сесії, вимагають валідний CSRF-токен у заголовку `X-CSRF-Token`, JSON-полі `csrf_token` або параметрі `$_POST['csrf_token']` (перевіряється через `hash_equals()`, при невідповідності - `403 Forbidden`).
- Мутації ресурсу `students` (`create`, `update`, `delete`, `bulk_update`) дозволені лише користувачу з роллю `teacher` у сесії (для гостя чи `student` - `403 Forbidden`).
- Виклик мутуючих дій через `GET` відхиляється кодом `405 Method Not Allowed` із заголовком `Allow: POST`.

## Службові HTTP-заголовки профілювання (збережено з КП-7)

- `X-Exec-Time-Ms` - час виконання запиту на сервері (мс);
- `X-Peak-Memory-MB` - пікове використання пам'яті процесом PHP (МБ);
- `X-SQL-Queries` - кількість SQL-запитів до MySQL за один HTTP-виклик;
- `X-Cache` - статус файлового кешу `topStudent()` (`HIT`, `MISS` або `BYPASS`).

## Перелік підтримуваних маршрутів

| Метод          | Маршрут                                           |   Вимоги безпеки   | Опис                                                                                      | Коди статусу                      |
| :------------- | :------------------------------------------------ | :----------------: | :---------------------------------------------------------------------------------------- | :-------------------------------- |
| `GET`          | `/api.php?resource=auth`                          |         -          | Статус авторизації, поточний користувач і `csrf_token` сесії                              | `200`                             |
| `POST`         | `/api.php?resource=auth&action=login`             |       `CSRF`       | Вхід у систему (`username`, `password`) з регенерацією ID сесії                           | `200`, `400`, `401`, `403`        |
| `POST`         | `/api.php?resource=auth&action=logout`            |       `CSRF`       | Завершення сесії користувача                                                              | `200`, `403`                      |
| `GET`          | `/api.php?resource=students`                      |         -          | Усі студенти з `group_average`, статусом, ЄКТС і кешованим `top_student`                  | `200`, `500`                      |
| `GET`          | `/api.php?resource=students&group_name={G}`       |         -          | Точна фільтрація за групою (індекс `idx_students_group_name`)                             | `200`, `400`, `500`               |
| `GET`          | `/api.php?resource=students&q={Q}`                |         -          | Живий пошук за частиною назви групи (`LIKE` з екрануванням `addcslashes`)                 | `200`, `400`, `500`               |
| `GET`          | `/api.php?resource=students&id={N}`               |         -          | Один запис студента за `id`                                                               | `200`, `400`, `404`, `500`        |
| `GET` / `POST` | `/api.php?resource=students&action=top`           |         -          | Найкращий студент загалом або в групі `group_name` (кеш TTL `60` с)                       | `200`, `400`, `404`, `500`        |
| `POST`         | `/api.php?resource=students`                      | `CSRF` + `teacher` | Створення студента (`name`, `group_name`, `average_grade`) + скидання кешу                | `201`, `400`, `403`, `500`        |
| `POST`         | `/api.php?resource=students&action=update&id={N}` | `CSRF` + `teacher` | Оновлення `average_grade` (`0..100`) + скидання кешу                                      | `200`, `400`, `403`, `404`, `500` |
| `POST`         | `/api.php?resource=students&action=delete&id={N}` | `CSRF` + `teacher` | Видалення студента за `id` (лише `POST`) + скидання кешу                                  | `200`, `400`, `403`, `404`, `500` |
| `POST`         | `/api.php?resource=students&action=bulk_update`   | `CSRF` + `teacher` | Масова зміна оцінок групи (`group_name`, `delta` у межах `-100..100`, обмеження `0..100`) | `200`, `400`, `403`, `404`, `500` |
