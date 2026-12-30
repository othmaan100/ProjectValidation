<?php
require_once __DIR__ . '/timezone.php';
/**
 * Hardened session start. Use pv_session_start() instead of session_start().
 *
 * - Cookie is HttpOnly (JavaScript can't read it) and SameSite=Lax (not sent on
 *   cross-site form posts), and Secure whenever the site is served over HTTPS.
 * - Strict mode makes PHP refuse session IDs it didn't issue (session fixation).
 */

if (!function_exists('pv_is_https')) {
    function pv_is_https()
    {
        if (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off') {
            return true;
        }
        if (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443) {
            return true;
        }
        // Behind a proxy / load balancer (common on shared hosting)
        if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
            return true;
        }
        return false;
    }
}

if (!function_exists('pv_session_start')) {
    function pv_session_start()
    {
        if (session_status() !== PHP_SESSION_NONE) {
            return;
        }
        if (!headers_sent()) {
            ini_set('session.use_strict_mode', '1');
            ini_set('session.use_only_cookies', '1');
            session_set_cookie_params([
                'lifetime' => 0,
                'path'     => '/',
                'secure'   => pv_is_https(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
        session_start();
    }
}

pv_session_start();
