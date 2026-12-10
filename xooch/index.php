<?php
require_once __DIR__ . '/xooch_auto_init.php';
session_start();
if (!empty($_SESSION['rama_portatil_auth'])) {
    header('Location: fichas.php');
} else {
    header('Location: login.php');
}
exit;




