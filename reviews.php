<?php
// ============================================================
// reviews.php — мини-бэкенд отзывов для АрмаРеза
// Загрузите этот файл на тот же хостинг, где лежит armarez.html.
// Требования: PHP 7.2+, право записи в текущую папку.
// Данные хранятся в reviews.json рядом со скриптом.
//
// Если хотите, чтобы отзывы публиковались только после вашего
// одобрения, поменяйте false на true в строке MODERATE.
// ============================================================

define('MODERATE', false);   // true = новые отзывы ждут проверки
define('MAX_REVIEWS', 500);  // сколько последних отзывов хранить
define('RATE_SECONDS', 3600);// не чаще 1 отзыва в час с одного IP

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin) {
    // разрешаем запросы с того же домена и любых поддоменов localhost для отладки
    if (preg_match('/^https?:\/\/([a-z0-9-]+\.)?localhost(:\d+)?$/i', $origin)
        || stripos($origin, $_SERVER['HTTP_HOST'] ?? '\x00NONEXISTENT') !== false) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Vary: Origin');
        header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type');
    }
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }

$storeFile = __DIR__ . '/reviews.json';
$rateFile  = __DIR__ . '/reviews_rate.json';

function fail(string $msg, int $code = 400): void {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}
function loadList(string $file): array {
    if (!file_exists($file)) return [];
    $list = json_decode((string)file_get_contents($file), true);
    return is_array($list) ? $list : [];
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    $list = loadList($storeFile);
    if (MODERATE) $list = array_values(array_filter($list, fn($r) => !empty($r['approved'])));
    echo json_encode(['ok' => true, 'reviews' => $list], JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail('Метод не поддерживается', 405);

$raw = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data)) fail('Неверный формат запроса');

$name   = trim((string)($data['name'] ?? ''));
$text   = trim((string)($data['text'] ?? ''));
$rating = (int)($data['rating'] ?? 0);

if ($rating < 1 || $rating > 5) fail('Оценка должна быть от 1 до 5');
if (mb_strlen($text) < 5)       fail('Отзыв слишком короткий');
if (mb_strlen($text) > 1000)    fail('Отзыв слишком длинный (до 1000 символов)');
$name = mb_substr($name, 0, 40);
if ($name === '') $name = 'Анонимно';

// простой анти-спам: не чаще одного отзыва в час с одного IP
$ip = $_SERVER['REMOTE_ADDR'] ?? '0';
$now = time();
$state = loadList($rateFile);
foreach ($state as $k => $t) if (!is_int($t) || $now - $t > 86400) unset($state[$k]);
if (isset($state[$ip]) && $now - (int)$state[$ip] < RATE_SECONDS) {
    fail('Вы уже оставляли отзыв недавно. Попробуйте позже.', 429);
}
$state[$ip] = $now;
file_put_contents($rateFile, json_encode($state), LOCK_EX);

$list = loadList($storeFile);
if (count($list) >= MAX_REVIEWS) $list = array_slice($list, -MAX_REVIEWS + 1);
$list[] = [
    'name'    => $name,
    'rating'  => $rating,
    'text'    => trim(strip_tags($text)),
    'date'    => gmdate('c'),
    'approved'=> MODERATE ? false : true,
];
file_put_contents($storeFile, json_encode($list, JSON_UNESCAPED_UNICODE), LOCK_EX);

$visible = MODERATE ? array_values(array_filter($list, fn($r) => !empty($r['approved']))) : $list;
echo json_encode([
    'ok'        => true,
    'moderated' => MODERATE,
    'reviews'   => $visible,
], JSON_UNESCAPED_UNICODE);
