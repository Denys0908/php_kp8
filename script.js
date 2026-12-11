// Зчитуємо CSRF-токен із метатега та права поточного користувача
const csrfMeta = document.querySelector('meta[name="csrf-token"]');
const csrfToken = csrfMeta ? csrfMeta.getAttribute('content') : '';
const isTeacher = document.body.dataset.isTeacher === '1';

// Основні елементи DOM
const topStudentBox = document.getElementById('topStudentBox');
const searchInput = document.getElementById('search');
const groupNav = document.getElementById('groupNav');
const loadingIndicator = document.getElementById('loadingIndicator');
const resultsBody = document.getElementById('resultsBody');
const resultsMessage = document.getElementById('resultsMessage');
const totalCount = document.getElementById('totalCount');

const addForm = document.getElementById('addForm');
const addSubmitBtn = document.getElementById('addSubmitBtn');
const nameInput = document.getElementById('name');
const groupInput = document.getElementById('group_name');
const gradeInput = document.getElementById('average_grade');
const formMessage = document.getElementById('formMessage');

const bulkForm = document.getElementById('bulkForm');
const bulkGroupSelect = document.getElementById('bulkGroup');
const bulkDeltaInput = document.getElementById('bulkDelta');
const bulkSubmitBtn = document.getElementById('bulkSubmitBtn');
const bulkMessage = document.getElementById('bulkMessage');
const bulkStorageHint = document.getElementById('bulkStorageHint');

// Ключ localStorage для збереження останньої обраної групи (перенесено з КП-2)
const STORAGE_KEY_GROUP = 'kp8_last_group';

// Захист від застарілих відповідей при швидкому вводі в пошук (перенесено з КП-5)
let activeSearchController = null;
let currentSearchId = 0;

// Стан поточного фільтра (точна група або живий LIKE-пошук)
let activeExactGroup = '';
let activeLiveQuery = searchInput ? searchInput.value.trim() : '';

// Показ і приховування сповіщень (лише через textContent — захист від DOM-XSS)
function showAlert(box, text, type) {
    if (!box) {
        return;
    }
    box.className = 'alert ' + (type === 'error' ? 'alert-error' : 'alert-success');
    box.textContent = text;
    box.hidden = false;
}

function hideAlert(box) {
    if (!box) {
        return;
    }
    box.hidden = true;
    box.textContent = '';
}

function getClientError(error) {
    if (error instanceof TypeError) {
        return 'Немає зв\'язку з сервером.';
    }
    return error.message;
}

async function getApiErrorMessage(response) {
    try {
        const data = await response.json();
        if (data && data.error) {
            return data.error;
        }
    } catch (e) {
        // Відповідь не у форматі JSON
    }
    return 'Сервер повернув помилку (код ' + response.status + ').';
}

// Збереження й відновлення останньої обраної групи в localStorage (КП-2)
function initBulkGroupStorage() {
    if (!bulkGroupSelect) {
        return;
    }

    const savedGroup = localStorage.getItem(STORAGE_KEY_GROUP);
    if (savedGroup) {
        for (const option of bulkGroupSelect.options) {
            if (option.value === savedGroup) {
                bulkGroupSelect.value = savedGroup;
                if (bulkStorageHint) {
                    bulkStorageHint.textContent = 'Відновлено останню обрану групу з localStorage: ' + savedGroup;
                }
                break;
            }
        }
    }

    bulkGroupSelect.addEventListener('change', function () {
        const val = bulkGroupSelect.value;
        if (val !== '') {
            localStorage.setItem(STORAGE_KEY_GROUP, val);
            if (bulkStorageHint) {
                bulkStorageHint.textContent = 'Групу ' + val + ' збережено в localStorage.';
            }
        } else {
            localStorage.removeItem(STORAGE_KEY_GROUP);
            if (bulkStorageHint) {
                bulkStorageHint.textContent = '';
            }
        }
    });
}

// Безпечне оновлення блоку найкращого студента (без innerHTML)
function renderTopStudent(best) {
    if (!topStudentBox) {
        return;
    }

    topStudentBox.textContent = '';
    if (!best) {
        topStudentBox.textContent = 'Дані про найкращого студента відсутні.';
        return;
    }

    const nameStrong = document.createElement('strong');
    nameStrong.textContent = best.name;

    const gradeStrong = document.createElement('strong');
    gradeStrong.textContent = Number(best.average_grade).toFixed(2);

    topStudentBox.appendChild(nameStrong);
    topStudentBox.appendChild(document.createTextNode(' (група ' + best.group_name + ') — середній бал: '));
    topStudentBox.appendChild(gradeStrong);
}

// Виведення службового повідомлення всередині таблиці
function renderTableMessage(text, isError) {
    resultsBody.textContent = '';

    const row = document.createElement('tr');
    const cell = document.createElement('td');
    cell.colSpan = isTeacher ? 7 : 6;
    cell.className = isError ? 'status-cell status-cell-error' : 'status-cell';
    cell.textContent = text;

    row.appendChild(cell);
    resultsBody.appendChild(row);
    totalCount.textContent = '0';
}

// Безпечна побудова рядка <tr> виключно через createElement і textContent (захист від XSS)
function createStudentRow(student) {
    const tr = document.createElement('tr');
    const gradeFormatted = Number(student.average_grade).toFixed(2);
    const isExcellent = student.status === 'Відмінник';

    tr.dataset.id = String(student.id);
    tr.dataset.name = student.name;
    tr.dataset.grade = gradeFormatted;
    if (isExcellent) {
        tr.className = 'row-excellent';
    }

    const tdId = document.createElement('td');
    tdId.textContent = String(student.id);

    const tdName = document.createElement('td');
    tdName.textContent = student.name;

    const tdGroup = document.createElement('td');
    tdGroup.textContent = student.group_name;

    const tdGrade = document.createElement('td');
    tdGrade.className = 'grade-cell';
    tdGrade.textContent = gradeFormatted;

    const tdGroupAvg = document.createElement('td');
    tdGroupAvg.textContent = student.group_average !== null && student.group_average !== undefined
        ? Number(student.group_average).toFixed(2)
        : '—';

    const tdStatus = document.createElement('td');
    const statusBadge = document.createElement('span');
    statusBadge.className = 'badge ' + (isExcellent ? 'badge-excellent' : 'badge-regular');
    statusBadge.textContent = student.status;

    const ectsBadge = document.createElement('span');
    ectsBadge.className = 'badge badge-letter';
    ectsBadge.textContent = student.ects;

    tdStatus.appendChild(statusBadge);
    tdStatus.appendChild(document.createTextNode(' '));
    tdStatus.appendChild(ectsBadge);

    tr.appendChild(tdId);
    tr.appendChild(tdName);
    tr.appendChild(tdGroup);
    tr.appendChild(tdGrade);
    tr.appendChild(tdGroupAvg);
    tr.appendChild(tdStatus);

    if (isTeacher) {
        const tdActions = document.createElement('td');
        tdActions.className = 'actions-cell';

        const editBtn = document.createElement('button');
        editBtn.type = 'button';
        editBtn.className = 'btn btn-edit';
        editBtn.textContent = 'Редагувати бал';

        const deleteBtn = document.createElement('button');
        deleteBtn.type = 'button';
        deleteBtn.className = 'btn btn-delete';
        deleteBtn.textContent = 'Видалити';

        tdActions.appendChild(editBtn);
        tdActions.appendChild(deleteBtn);
        tr.appendChild(tdActions);
    }

    return tr;
}

// Завантаження списку студентів через оптимізований API (GET /api.php?resource=students)
async function loadStudents(options = {}) {
    const exactGroup = options.exactGroup !== undefined ? options.exactGroup : activeExactGroup;
    const liveQuery = options.liveQuery !== undefined ? options.liveQuery : activeLiveQuery;

    activeExactGroup = exactGroup;
    activeLiveQuery = liveQuery;

    if (activeSearchController !== null) {
        activeSearchController.abort();
    }

    const controller = new AbortController();
    activeSearchController = controller;
    const requestId = ++currentSearchId;

    loadingIndicator.hidden = false;

    let url = 'api.php?resource=students';
    if (exactGroup !== '') {
        url += '&group_name=' + encodeURIComponent(exactGroup);
    } else if (liveQuery !== '') {
        url += '&q=' + encodeURIComponent(liveQuery);
    }

    try {
        const response = await fetch(url, { signal: controller.signal });
        if (!response.ok) {
            throw new Error(await getApiErrorMessage(response));
        }

        const payload = await response.json();
        if (requestId !== currentSearchId) {
            return;
        }

        const students = payload.data && Array.isArray(payload.data.students) ? payload.data.students : [];
        const best = payload.data ? payload.data.top_student : null;

        renderTopStudent(best);

        if (students.length === 0) {
            renderTableMessage('Студентів за вашим запитом не знайдено.', false);
            return;
        }

        resultsBody.textContent = '';
        students.forEach(function (student) {
            resultsBody.appendChild(createStudentRow(student));
        });
        totalCount.textContent = String(students.length);
    } catch (error) {
        if (error.name === 'AbortError' || requestId !== currentSearchId) {
            return;
        }
        renderTableMessage('Не вдалося завантажити список: ' + getClientError(error), true);
    } finally {
        if (requestId === currentSearchId) {
            loadingIndicator.hidden = true;
            activeSearchController = null;
        }
    }
}

// Підсвічування активної кнопки групи у фільтрі
function setActiveGroupLink(groupName) {
    if (!groupNav) {
        return;
    }
    groupNav.querySelectorAll('.group-link').forEach(function (link) {
        link.classList.toggle('active', link.dataset.group === groupName);
    });
}

// Inline-редагування average_grade (Варіант №11, POST + X-CSRF-Token)
function startGradeEdit(tr) {
    hideAlert(resultsMessage);

    const id = Number(tr.dataset.id);
    const studentName = tr.dataset.name || '';
    const currentGrade = Number(tr.dataset.grade || 0).toFixed(2);
    const tdGrade = tr.querySelector('.grade-cell');
    const tdActions = tr.querySelector('.actions-cell');

    if (!tdGrade || !tdActions) {
        return;
    }

    tdGrade.textContent = '';
    const input = document.createElement('input');
    input.type = 'number';
    input.className = 'grade-input';
    input.min = '0';
    input.max = '100';
    input.step = '0.01';
    input.value = currentGrade;
    tdGrade.appendChild(input);

    tdActions.textContent = '';

    const saveBtn = document.createElement('button');
    saveBtn.type = 'button';
    saveBtn.className = 'btn btn-save';
    saveBtn.textContent = 'Зберегти';

    const cancelBtn = document.createElement('button');
    cancelBtn.type = 'button';
    cancelBtn.className = 'btn btn-cancel';
    cancelBtn.textContent = 'Скасувати';

    function restoreRow(gradeText) {
        tdGrade.textContent = gradeText;
        tdActions.textContent = '';

        const editBtn = document.createElement('button');
        editBtn.type = 'button';
        editBtn.className = 'btn btn-edit';
        editBtn.textContent = 'Редагувати бал';

        const deleteBtn = document.createElement('button');
        deleteBtn.type = 'button';
        deleteBtn.className = 'btn btn-delete';
        deleteBtn.textContent = 'Видалити';

        tdActions.appendChild(editBtn);
        tdActions.appendChild(deleteBtn);
    }

    async function saveGrade() {
        if (saveBtn.disabled) {
            return;
        }

        const rawValue = input.value.trim();
        const numericValue = Number(rawValue);

        if (rawValue === '' || Number.isNaN(numericValue) || numericValue < 0 || numericValue > 100) {
            showAlert(resultsMessage, 'Середній бал має бути числом від 0 до 100.', 'error');
            input.focus();
            return;
        }

        saveBtn.disabled = true;
        cancelBtn.disabled = true;
        input.disabled = true;
        saveBtn.textContent = 'Збереження...';

        try {
            const response = await fetch('api.php?resource=students&action=update&id=' + encodeURIComponent(id), {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': csrfToken,
                },
                body: JSON.stringify({
                    average_grade: numericValue,
                    csrf_token: csrfToken,
                }),
            });

            if (!response.ok) {
                throw new Error(await getApiErrorMessage(response));
            }

            const payload = await response.json();
            const updatedGrade = Number(payload.data.average_grade).toFixed(2);

            await loadStudents();
            showAlert(
                resultsMessage,
                'Середній бал для «' + studentName + '» оновлено до ' + updatedGrade + '.',
                'success'
            );
        } catch (error) {
            showAlert(resultsMessage, 'Помилка оновлення балу: ' + getClientError(error), 'error');
            saveBtn.disabled = false;
            cancelBtn.disabled = false;
            input.disabled = false;
            saveBtn.textContent = 'Зберегти';
        }
    }

    saveBtn.addEventListener('click', saveGrade);
    cancelBtn.addEventListener('click', function () {
        hideAlert(resultsMessage);
        restoreRow(currentGrade);
    });

    input.addEventListener('keydown', function (event) {
        if (event.key === 'Enter') {
            saveGrade();
        } else if (event.key === 'Escape') {
            hideAlert(resultsMessage);
            restoreRow(currentGrade);
        }
    });

    tdActions.appendChild(saveBtn);
    tdActions.appendChild(cancelBtn);
    input.focus();
    input.select();
}

// Крок 5 методички: видалення лише через POST + CSRF + підтвердження confirm()
async function handleDeleteStudent(tr) {
    hideAlert(resultsMessage);

    const id = Number(tr.dataset.id);
    const studentName = tr.dataset.name || '';

    if (!window.confirm('Ви впевнені, що хочете видалити цей запис?')) {
        return;
    }

    try {
        const response = await fetch('api.php?resource=students&action=delete&id=' + encodeURIComponent(id), {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrfToken,
            },
            body: JSON.stringify({
                id: id,
                csrf_token: csrfToken,
            }),
        });

        if (!response.ok) {
            throw new Error(await getApiErrorMessage(response));
        }

        await loadStudents();
        showAlert(resultsMessage, 'Запис студента «' + studentName + '» (ID: ' + id + ') видалено.', 'success');
    } catch (error) {
        showAlert(resultsMessage, 'Помилка видалення: ' + getClientError(error), 'error');
    }
}

// Делегування кліків по кнопках у таблиці (працює для PHP-рядків і AJAX-рядків)
if (resultsBody) {
    resultsBody.addEventListener('click', function (event) {
        const editBtn = event.target.closest('.btn-edit');
        if (editBtn) {
            const tr = editBtn.closest('tr');
            if (tr) {
                startGradeEdit(tr);
            }
            return;
        }

        const deleteBtn = event.target.closest('.btn-delete');
        if (deleteBtn) {
            const tr = deleteBtn.closest('tr');
            if (tr) {
                handleDeleteStudent(tr);
            }
        }
    });
}

// Фільтрація кліком по кнопках груп
if (groupNav) {
    groupNav.addEventListener('click', function (event) {
        const link = event.target.closest('.group-link');
        if (!link) {
            return;
        }
        event.preventDefault();
        const selected = link.dataset.group || '';
        if (searchInput) {
            searchInput.value = selected;
        }
        setActiveGroupLink(selected);
        loadStudents({ exactGroup: selected, liveQuery: '' });
    });
}

// Живий пошук за group_name на подію input
if (searchInput) {
    searchInput.addEventListener('input', function () {
        const value = searchInput.value.trim();
        setActiveGroupLink('');
        loadStudents({ exactGroup: '', liveQuery: value });
    });
}

// Додавання студента через AJAX (POST + X-CSRF-Token)
if (addForm) {
    addForm.addEventListener('submit', async function (event) {
        event.preventDefault();
        if (addSubmitBtn.disabled) {
            return;
        }

        hideAlert(formMessage);
        hideAlert(resultsMessage);

        const payload = {
            name: nameInput.value.trim(),
            group_name: groupInput.value.trim(),
            average_grade: gradeInput.value.trim(),
            csrf_token: csrfToken,
        };

        addSubmitBtn.disabled = true;
        addSubmitBtn.textContent = 'Додавання...';

        try {
            const response = await fetch('api.php?resource=students', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': csrfToken,
                },
                body: JSON.stringify(payload),
            });

            if (!response.ok) {
                throw new Error(await getApiErrorMessage(response));
            }

            const result = await response.json();
            const created = result.data;

            await loadStudents();
            showAlert(
                formMessage,
                'Студента «' + created.name + '» успішно додано (ID: ' + created.id + ').',
                'success'
            );
            addForm.reset();
        } catch (error) {
            showAlert(formMessage, 'Помилка додавання: ' + getClientError(error), 'error');
        } finally {
            addSubmitBtn.disabled = false;
            addSubmitBtn.textContent = 'Додати студента';
        }
    });
}

// Варіант №11: масова зміна оцінок групи через AJAX (POST + X-CSRF-Token)
if (bulkForm) {
    bulkForm.addEventListener('submit', async function (event) {
        event.preventDefault();
        if (bulkSubmitBtn.disabled) {
            return;
        }

        hideAlert(bulkMessage);
        hideAlert(resultsMessage);

        const groupName = bulkGroupSelect.value.trim();
        const deltaRaw = bulkDeltaInput.value.trim();
        const deltaNum = Number(deltaRaw);

        if (groupName === '' || deltaRaw === '' || Number.isNaN(deltaNum) || deltaNum === 0 || deltaNum < -100 || deltaNum > 100) {
            showAlert(bulkMessage, 'Оберіть групу та введіть ненульову зміну балу в межах від -100 до 100.', 'error');
            return;
        }

        if (!window.confirm('Змінити оцінки всім студентам групи ' + groupName + ' на ' + deltaNum + '?')) {
            return;
        }

        bulkSubmitBtn.disabled = true;
        bulkSubmitBtn.textContent = 'Оновлення...';

        try {
            const response = await fetch('api.php?resource=students&action=bulk_update', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': csrfToken,
                },
                body: JSON.stringify({
                    group_name: groupName,
                    delta: deltaNum,
                    csrf_token: csrfToken,
                }),
            });

            if (!response.ok) {
                throw new Error(await getApiErrorMessage(response));
            }

            const result = await response.json();
            const info = result.data;

            await loadStudents();
            showAlert(
                bulkMessage,
                'Оцінки групи ' + info.group_name + ' змінено на ' + info.delta + ' (оновлено записів: ' + info.updated_rows + ').',
                'success'
            );
            bulkDeltaInput.value = '';
        } catch (error) {
            showAlert(bulkMessage, 'Помилка масового оновлення: ' + getClientError(error), 'error');
        } finally {
            bulkSubmitBtn.disabled = false;
            bulkSubmitBtn.textContent = 'Оновити оцінки групи';
        }
    });
}

initBulkGroupStorage();