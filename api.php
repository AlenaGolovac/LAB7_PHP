<?php
declare(strict_types=1);

// Практична робота №7
// Варіант 11 — Система обліку студентів/оцінок
// Крок 6 — реалізація файлового кешування

ini_set('display_errors', '0');
ini_set('log_errors', '1');

header('Content-Type: application/json; charset=utf-8');

// Час життя кешу — 60 секунд
const CACHE_TTL = 60;

// Початкові показники профілювання
$start = microtime(true);
$memoryBefore = memory_get_peak_usage(true);

// Лічильник SQL-запитів
$sqlQueryCount = 0;

// Профілювання API-ендпоінтів
if (($_GET['resource'] ?? null) === 'students') {

    register_shutdown_function(
        function () use ($start, $memoryBefore, &$sqlQueryCount): void {

            $end = microtime(true);
            $memoryAfter = memory_get_peak_usage(true);

            // Час виконання в мілісекундах
            $elapsed = ($end - $start) * 1000;

            // Використання пам'яті в мегабайтах
            $memoryBeforeMB = $memoryBefore / 1024 / 1024;
            $memoryAfterMB = $memoryAfter / 1024 / 1024;

            error_log(sprintf(
                '[PROFILE] Час виконання: %.3f мс | Пам\'ять до: %.2f МБ | Пікова пам\'ять після: %.2f МБ',
                $elapsed,
                $memoryBeforeMB,
                $memoryAfterMB
            ));

            error_log(
                '[SQL] Кількість SQL-запитів: ' . $sqlQueryCount
            );
        }
    );
}

// Формування JSON-відповіді
function sendResponse(int $status, array $payload): never {
    http_response_code($status);

    echo json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

// Формування відповіді з помилкою
function errorResponse(int $status, string $message): never {
    sendResponse($status, [
        'success' => false,
        'error' => $message
    ]);
}

// Безпечне отримання параметрів URL
function getQueryParam(string $name): ?string {
    if (!array_key_exists($name, $_GET)) {
        return null;
    }

    if (!is_string($_GET[$name])) {
        errorResponse(400, "Некоректний параметр: $name");
    }

    return $_GET[$name];
}

// Перевірка ID студента
function parsePositiveId(string $id): int {
    $value = filter_var(
        $id,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if ($value === false) {
        errorResponse(400, 'Некоректний ID студента');
    }

    return $value;
}

// Підготовка даних студента для JSON
function normalizeStudent(array $student): array {
    return [
        'id' => (int)$student['id'],
        'name' => (string)$student['name'],
        'group_name' => (string)$student['group_name'],
        'average_grade' => (float)$student['average_grade']
    ];
}

// Обгортка для підрахунку викликів query()
function countedQuery(PDO $pdo, string $sql): PDOStatement {
    global $sqlQueryCount;

    $sqlQueryCount++;

    return $pdo->query($sql);
}

// Обгортка для підрахунку викликів execute()
function countedExecute(
    PDOStatement $stmt,
    array $params = []
): bool {
    global $sqlQueryCount;

    $sqlQueryCount++;

    return $stmt->execute($params);
}

// Отримання директорії файлового кешу
function getCacheDirectory(): string {
    return sys_get_temp_dir()
        . '/lab7_students_'
        . hash('sha256', __DIR__);
}

// Формування шляху до файлу кешу
function getCacheFile(string $key): string {
    return getCacheDirectory()
        . '/'
        . hash('sha256', $key)
        . '.json';
}

// Читання даних із файлового кешу
function readCache(string $key): ?array {
    $file = getCacheFile($key);

    if (!is_file($file)) {
        return null;
    }

    $modified = filemtime($file);

    // Перевірка часу життя кешу
    if (
        $modified === false ||
        time() - $modified >= CACHE_TTL
    ) {
        return null;
    }

    $content = @file_get_contents($file);

    if ($content === false) {
        return null;
    }

    $data = json_decode($content, true);

    if (!is_array($data)) {
        return null;
    }

    return $data;
}

// Запис результату у файловий кеш
function writeCache(string $key, array $data): void {
    $directory = getCacheDirectory();

    // Автоматичне створення директорії
    if (
        !is_dir($directory) &&
        !@mkdir($directory, 0700, true) &&
        !is_dir($directory)
    ) {
        error_log('[CACHE] Не вдалося створити директорію');
        return;
    }

    $file = getCacheFile($key);

    $json = json_encode(
        $data,
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );

    if ($json === false) {
        return;
    }

    // Тимчасовий файл для безпечного запису
    $temporaryFile = @tempnam($directory, 'tmp_');

    if ($temporaryFile === false) {
        error_log('[CACHE] Помилка створення файлу');
        return;
    }

    if (
        @file_put_contents(
            $temporaryFile,
            $json,
            LOCK_EX
        ) === false ||
        !@rename($temporaryFile, $file)
    ) {
        @unlink($temporaryFile);
        error_log('[CACHE] Помилка запису кешу');
        return;
    }

    error_log('[CACHE] Дані збережено, TTL = 60 секунд');
}

// Інвалідація кешу після зміни даних
function invalidateCache(): void {
    $files = glob(getCacheDirectory() . '/*.json');

    $deleted = 0;
    $failed = 0;

    foreach ($files ?: [] as $file) {
        if (@unlink($file)) {
            $deleted++;
        } else {
            $failed++;
        }
    }

    error_log(
        '[CACHE INVALIDATED] Видалено файлів: '
        . $deleted
        . ', помилок видалення: '
        . $failed
    );
}

// GET — отримання списку студентів
// Оптимізований сценарій без проблеми N+1
function getStudents(PDO $pdo): never {

    // Один SQL-запит із GROUP BY та JOIN
    $stmt = countedQuery(
        $pdo,
        'SELECT
            s.id,
            s.name,
            s.group_name,
            s.average_grade,
            g.group_average_grade
         FROM students AS s
         JOIN (
             SELECT
                 group_name,
                 AVG(average_grade) AS group_average_grade
             FROM students
             GROUP BY group_name
         ) AS g
         ON s.group_name = g.group_name
         ORDER BY s.id'
    );

    $students = [];

    // Формування списку без SQL-запитів у циклі
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {

        $student = normalizeStudent($row);

        $student['group_average_grade'] = round(
            (float)$row['group_average_grade'],
            2
        );

        $students[] = $student;
    }

    sendResponse(200, [
        'success' => true,
        'data' => $students
    ]);
}

// GET — отримання студента за ID
function getStudentById(PDO $pdo, string $id): never {
    $studentId = parsePositiveId($id);

    $stmt = $pdo->prepare(
        'SELECT id, name, group_name, average_grade
         FROM students
         WHERE id = :id'
    );

    countedExecute($stmt, [
        'id' => $studentId
    ]);

    $student = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($student === false) {
        errorResponse(404, 'Студента не знайдено');
    }

    sendResponse(200, [
        'success' => true,
        'data' => normalizeStudent($student)
    ]);
}

// Отримання даних POST-запиту
function getPostData(): array {
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';

    if (stripos($contentType, 'application/json') !== false) {
        $raw = file_get_contents('php://input');

        try {
            $input = json_decode(
                $raw === false ? '' : $raw,
                false,
                512,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException $e) {
            errorResponse(400, 'Некоректний формат JSON');
        }

        if (!$input instanceof stdClass) {
            errorResponse(400, 'Очікується JSON-об’єкт');
        }

        return (array)$input;
    }

    return $_POST;
}

// POST — створення нового студента
function createStudent(PDO $pdo): never {
    $input = getPostData();

    // Перевірка обов'язкових полів
    foreach (['name', 'group_name', 'average_grade'] as $field) {
        if (
            !array_key_exists($field, $input) ||
            !is_scalar($input[$field]) ||
            is_bool($input[$field]) ||
            trim((string)$input[$field]) === ''
        ) {
            errorResponse(
                400,
                "Відсутнє або некоректне поле: $field"
            );
        }
    }

    $name = trim((string)$input['name']);
    $groupName = trim((string)$input['group_name']);
    $gradeRaw = (string)$input['average_grade'];

    // Перевірка довжини полів
    if (
        mb_strlen($name, 'UTF-8') > 100 ||
        mb_strlen($groupName, 'UTF-8') > 50
    ) {
        errorResponse(
            400,
            'Перевищено допустиму довжину поля'
        );
    }

    // Перевірка середнього бала
    if (
        !is_numeric($gradeRaw) ||
        !is_finite((float)$gradeRaw) ||
        (float)$gradeRaw < 0 ||
        (float)$gradeRaw > 100
    ) {
        errorResponse(
            400,
            'Середній бал має бути числом від 0 до 100'
        );
    }

    $grade = round((float)$gradeRaw, 2);

    // Додавання нового студента
    $stmt = $pdo->prepare(
        'INSERT INTO students
         (name, group_name, average_grade)
         VALUES (:name, :group_name, :average_grade)'
    );

    countedExecute($stmt, [
        'name' => $name,
        'group_name' => $groupName,
        'average_grade' => $grade
    ]);

    // Інвалідація кешу після зміни бази даних
    invalidateCache();

    // Отримання ID нового студента
    $newId = (int)$pdo->lastInsertId();

    // Отримання створеного запису
    $stmt = $pdo->prepare(
        'SELECT id, name, group_name, average_grade
         FROM students
         WHERE id = :id'
    );

    countedExecute($stmt, [
        'id' => $newId
    ]);

    $student = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($student === false) {
        errorResponse(
            500,
            'Не вдалося отримати створений запис'
        );
    }

    // Успішне створення — HTTP 201
    sendResponse(201, [
        'success' => true,
        'data' => normalizeStudent($student)
    ]);
}

// POST action=top — найкращий студент у групі
// Реалізація файлового кешування
function getTopStudent(): never {
    $input = getPostData();

    // Перевірка обов'язкового поля group_name
    if (
        !isset($input['group_name']) ||
        !is_string($input['group_name']) ||
        trim($input['group_name']) === ''
    ) {
        errorResponse(
            400,
            'Відсутнє або некоректне поле: group_name'
        );
    }

    $groupName = trim($input['group_name']);

    if (mb_strlen($groupName, 'UTF-8') > 50) {
        errorResponse(
            400,
            'Некоректна довжина назви групи'
        );
    }

    // Формування окремого ключа кешу для групи
    $cacheKey = 'top_student_' . $groupName;

    // Перевірка наявності актуального кешу
    $cachedStudent = readCache($cacheKey);

    if ($cachedStudent !== null) {

        error_log(
            '[CACHE HIT] Група: ' . $groupName
        );

        header('X-Cache: HIT');

        sendResponse(200, [
            'success' => true,
            'data' => $cachedStudent
        ]);
    }

    // Якщо кеш відсутній або застарів
    error_log(
        '[CACHE MISS] Група: ' . $groupName
    );

    header('X-Cache: MISS');

    // Підключення до БД тільки за відсутності кешу
    $pdo = connectDatabase();

    // Пошук студента з максимальним середнім балом
    $stmt = $pdo->prepare(
        'SELECT id, name, group_name, average_grade
         FROM students
         WHERE group_name = :group_name
         ORDER BY average_grade DESC, id ASC
         LIMIT 1'
    );

    countedExecute($stmt, [
        'group_name' => $groupName
    ]);

    $student = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($student === false) {
        errorResponse(
            404,
            'У вказаній групі студентів не знайдено'
        );
    }

    $student = normalizeStudent($student);

    // Збереження результату у файловому кеші
    writeCache($cacheKey, $student);

    // Формування JSON-відповіді
    sendResponse(200, [
        'success' => true,
        'data' => $student
    ]);
}

// Підключення до бази даних MySQL
function connectDatabase(): PDO {
    return new PDO(
        'mysql:host=localhost;port=3306;dbname=students_db;charset=utf8mb4',
        'root',
        '',
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        ]
    );
}

// Отримання HTTP-методу та параметрів запиту
$method = $_SERVER['REQUEST_METHOD'] ?? '';
$resource = getQueryParam('resource');
$id = getQueryParam('id');
$action = getQueryParam('action');

// Перевірка ресурсу
if ($resource !== 'students') {
    errorResponse(404, 'Ресурс не знайдено');
}

// Перевірка HTTP-методу
if ($method !== 'GET' && $method !== 'POST') {
    header('Allow: GET, POST');

    errorResponse(405, 'Метод не підтримується');
}

// Перевірка параметрів маршрутизації
if ($method === 'GET' && $action !== null) {
    errorResponse(
        400,
        'Параметр action не підтримується для GET'
    );
}

if ($method === 'POST' && $id !== null) {
    errorResponse(
        400,
        'Параметр id не підтримується для POST'
    );
}

if (
    $method === 'POST' &&
    $action !== null &&
    $action !== 'top'
) {
    errorResponse(400, 'Невідома дія');
}

// Виконання API-запитів
try {

    // POST — доменна дія action=top
    // При CACHE HIT підключення до MySQL не потрібне
    if ($method === 'POST' && $action === 'top') {
        getTopStudent();
    }

    $pdo = connectDatabase();

    // GET — список або один студент
    if ($method === 'GET') {
        if ($id === null) {
            getStudents($pdo);
        }

        getStudentById($pdo, $id);
    }

    // POST — створення студента
    createStudent($pdo);

} catch (PDOException $e) {
    error_log('Database error in api.php: ' . $e->getCode());

    errorResponse(
        500,
        'Помилка роботи з базою даних'
    );

} catch (Throwable $e) {
    error_log(
        'Server error in api.php: ' . get_class($e)
    );

    errorResponse(
        500,
        'Внутрішня помилка сервера'
    );
}
