<?php
require_once __DIR__ . '/inc/bootstrap.php';
if (!empty($_SESSION['user'])) { header('Location: ' . BASE . '/home.php'); exit; }
header('Location: ' . BASE . '/login.php'); exit;
