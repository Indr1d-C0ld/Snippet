<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
require __DIR__ . '/lib_nlp.php';

/** Coordinate del dispositivo -> luogo gia' usato li' vicino. In POST: la posizione non finisce nei log. */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (!auth_user()) { http_response_code(401); echo '{"ok":false,"login":true}'; exit; }
$p = $_SERVER['REQUEST_METHOD'] === 'POST' ? place_parse((string)($_POST['at'] ?? '')) : null;
if ($p === null || $p['lat'] === null) { http_response_code(400); echo '{"ok":false}'; exit; }
$p['name'] = place_near(db_ro(), $p['lat'], $p['lon']) ?? '';
echo json_encode(['ok' => true, 'known' => $p['name'] !== '', 'text' => place_text($p)], JSON_UNESCAPED_UNICODE);
