<?php
require __DIR__ . '/_boot.php';
start_session();
$_SESSION = [];
session_destroy();
header('Location: ./');
