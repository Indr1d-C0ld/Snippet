<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
require __DIR__ . '/lib_files.php';
require_login();

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) { http_response_code(400); die('id mancante'); }

session_write_close();   // un video in riproduzione non deve bloccare le altre pagine
attachment_send(db_ro(), $id);
