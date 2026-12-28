<?php

// Removed: validate_topic_with_chatgpt() (called the retired text-davinci-003 model; topic
// checks now live in includes/topic_validation.php) and upload_file() (trusted the browser-sent
// MIME type and kept the uploaded file name). Neither was used anywhere.

function calculateSimilarity($str1, $str2) {
    similar_text(strtolower($str1), strtolower($str2), $similarity);
    return $similarity;
}

// CSRF Protection Functions
function generate_csrf_token() {
    if (session_status() === PHP_SESSION_NONE) {
        require_once __DIR__ . '/session.php'; pv_session_start();
    }
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verify_csrf_token($token) {
    if (session_status() === PHP_SESSION_NONE) {
        require_once __DIR__ . '/session.php'; pv_session_start();
    }
    return isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
}

function csrf_field() {
    $token = generate_csrf_token();
    return '<input type="hidden" name="csrf_token" value="' . $token . '">';
}