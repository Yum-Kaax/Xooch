<?php
require_once __DIR__ . '/xooch_auto_init.php';
session_start();
session_destroy();
header('Location: login.php');
exit;