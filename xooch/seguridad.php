<?php
require_once __DIR__ . '/crypto_xooch.php';
if (session_status() === PHP_SESSION_NONE) {
    @ini_set('session.cookie_httponly', '1');
    @ini_set('session.use_strict_mode', '1');
    @ini_set('session.cookie_samesite', 'Strict');
}
if (!headers_sent()) {
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
}
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (!function_exists('asegurarSesionActiva')) {
    function asegurarSesionActiva() {
        if (empty($_SESSION['rama_user']) && empty($_SESSION['usuario']) && empty($_SESSION['autenticado'])) {
            header('Location: login.php');
            exit;
        }
    }
}
asegurarSesionActiva();