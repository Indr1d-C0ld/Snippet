<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';

/**
 * Stato dell'accesso, per pwa.js: prima di inviare un testo scritto con calma
 * si chiede il token CSRF di adesso, che dopo una sessione scaduta (e riaperta
 * da "Ricordami") non e' piu' quello stampato nella pagina.
 * Solo stessa origine: nessun header CORS, quindi altri siti non lo leggono.
 */
$u = auth_user();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode($u !== null ? ['ok' => true, 'csrf' => csrf_token()] : ['ok' => false, 'login' => true]);
