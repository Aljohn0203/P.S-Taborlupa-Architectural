<?php
require_once 'includes.php';
header('Location: ' . (current_user() ? 'app.html' : 'login.php'));
exit;
