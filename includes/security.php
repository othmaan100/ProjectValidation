<?php
require_once __DIR__ . '/timezone.php';
/**
 * Central security helpers.
 *
 *  - pv_protect_page():   CSRF check on every POST + automatic token injection
 *                         into every POST form and every fetch/XHR POST.
 *  - safe_error():        never shows database/SQL errors to users.
 *  - pv_login_*():        login attempt throttling (no database changes needed).
 *  - pv_is_weak_password(): detects default/guessable passwords at login so the
 *                         user can be forced to change them.
 */

require_once __DIR__ . '/session.php';

/* ------------------------------------------------------------------ */
/*  Errors                                                            */
/* ------------------------------------------------------------------ */

if (!function_exists('safe_error')) {
    /**
     * Message that is safe to show to a user for a caught exception.
     * Validation messages the app throws itself (new Exception("Score must be...")) are
     * shown as-is; database/driver errors are logged and replaced by a generic message.
     */
    function safe_error($e)
    {
        if ($e instanceof PDOException || $e instanceof Error || stripos(get_class($e), 'PhpSpreadsheet') !== false) {
            error_log('[ProjectValidation] ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            return 'A system error occurred. Please try again, or contact the administrator if it continues.';
        }
        return $e->getMessage();
    }
}

/* ------------------------------------------------------------------ */
/*  CSRF                                                              */
/* ------------------------------------------------------------------ */

if (!function_exists('pv_csrf_token')) {
    function pv_csrf_token()
    {
        pv_session_start();
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }
}

if (!function_exists('pv_csrf_valid')) {
    function pv_csrf_valid()
    {
        $sent = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        return is_string($sent) && $sent !== '' && !empty($_SESSION['csrf_token'])
            && hash_equals($_SESSION['csrf_token'], $sent);
    }
}

if (!function_exists('pv_enforce_csrf')) {
    /** Reject any POST request that doesn't carry this session's CSRF token. */
    function pv_enforce_csrf()
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || pv_csrf_valid()) {
            return;
        }

        // An upload bigger than post_max_size arrives with an empty $_POST, token included.
        $too_large = empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0;
        $msg = $too_large
            ? 'The request was too large (the file may exceed the upload limit). Please try a smaller file.'
            : 'Your session expired or the request was invalid. Please go back, refresh the page and try again.';

        http_response_code(403);
        $wants_json = (isset($_SERVER['HTTP_ACCEPT']) && stripos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false)
            || (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
            || !empty($_POST['ajax'])
            || (isset($_SERVER['HTTP_X_CSRF_TOKEN']) && !isset($_POST['csrf_token']));
        if ($wants_json) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'status' => 'error', 'message' => $msg]);
        } else {
            header('Content-Type: text/html; charset=UTF-8');
            echo '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>Request blocked</title></head>'
                . '<body style="font-family:sans-serif;max-width:560px;margin:80px auto;text-align:center;color:#2d3436">'
                . '<h2>Request could not be completed</h2><p>' . htmlspecialchars($msg) . '</p>'
                . '<p><a href="javascript:history.back()">&larr; Go back</a></p></body></html>';
        }
        exit();
    }
}

if (!function_exists('pv_csrf_output_filter')) {
    /**
     * Output-buffer callback: adds the CSRF token to every POST form, plus a small script
     * that adds it to forms created by JavaScript and to fetch()/XMLHttpRequest POSTs.
     * Non-HTML responses (JSON, downloads, spreadsheets) pass through untouched.
     */
    function pv_csrf_output_filter($html)
    {
        foreach (headers_list() as $h) {
            if (stripos($h, 'Content-Type:') === 0 && stripos($h, 'text/html') === false) {
                return $html;
            }
            if (stripos($h, 'Content-Disposition:') === 0) {
                return $html;
            }
        }
        if (stripos($html, '<form') === false && stripos($html, '</body>') === false) {
            return $html;
        }

        $token = htmlspecialchars($_SESSION['csrf_token'] ?? '', ENT_QUOTES, 'UTF-8');
        if ($token === '') {
            return $html;
        }
        $field = '<input type="hidden" name="csrf_token" value="' . $token . '">';

        $html = preg_replace_callback('/<form\b[^>]*>/i', function ($m) use ($field) {
            return preg_match('/\bmethod\s*=\s*["\']?\s*post\b/i', $m[0]) ? $m[0] . $field : $m[0];
        }, $html);

        $script = '<script>(function(){var t=' . json_encode($_SESSION['csrf_token']) . ';'
            . 'function same(u){try{return new URL(u,location.href).origin===location.origin;}catch(e){return true;}}'
            . 'function addField(f){if(!f||String(f.method).toLowerCase()!=="post")return;'
            . 'if(f.querySelector&&f.querySelector("input[name=csrf_token]"))return;'
            . 'var i=document.createElement("input");i.type="hidden";i.name="csrf_token";i.value=t;f.appendChild(i);}'
            . 'document.addEventListener("submit",function(e){addField(e.target);},true);'
            . 'var ps=HTMLFormElement.prototype.submit;HTMLFormElement.prototype.submit=function(){addField(this);return ps.apply(this,arguments);};'
            . 'if(window.fetch){var of=window.fetch;window.fetch=function(input,init){init=init||{};'
            . 'var m=(init.method||(input&&input.method)||"GET").toUpperCase();var u=(typeof input==="string")?input:(input&&input.url);'
            . 'if(m==="POST"&&same(u)){var h=new Headers(init.headers||(input&&input.headers)||{});h.set("X-CSRF-Token",t);init.headers=h;}'
            . 'return of.call(this,input,init);};}'
            . 'var oo=XMLHttpRequest.prototype.open,os=XMLHttpRequest.prototype.send;'
            . 'XMLHttpRequest.prototype.open=function(m,u){this._pvPost=String(m).toUpperCase()==="POST"&&same(u);return oo.apply(this,arguments);};'
            . 'XMLHttpRequest.prototype.send=function(){if(this._pvPost){try{this.setRequestHeader("X-CSRF-Token",t);}catch(e){}}return os.apply(this,arguments);};'
            . '})();</script>';

        // Run before any page script so early fetch()/XHR calls are covered too.
        if (preg_match('/<head\b[^>]*>/i', $html)) {
            return preg_replace('/<head\b[^>]*>/i', '$0' . $script, $html, 1);
        }
        return $script . $html;
    }
}

if (!function_exists('pv_protect_page')) {
    /** Call once near the top of every page that uses a login session. */
    function pv_protect_page()
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        pv_csrf_token();
        pv_enforce_csrf();
        ob_start('pv_csrf_output_filter');
    }
}

/* ------------------------------------------------------------------ */
/*  Login throttling (file based, so no database changes are needed)  */
/* ------------------------------------------------------------------ */

const PV_LOGIN_MAX_PER_ACCOUNT = 5;    // failed tries per username from one IP...
const PV_LOGIN_MAX_PER_IP      = 20;   // ...or across all usernames from one IP
const PV_LOGIN_WINDOW          = 900;  // within 15 minutes, then locked for 15 minutes

if (!function_exists('pv_throttle_dir')) {
    function pv_throttle_dir()
    {
        $dir = dirname(__DIR__) . '/storage/login_throttle';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
            @file_put_contents(dirname(__DIR__) . '/storage/.htaccess', "Require all denied\n");
        }
        if (!is_dir($dir) || !is_writable($dir)) {
            $dir = sys_get_temp_dir() . '/pv_login_throttle';
            if (!is_dir($dir)) {
                @mkdir($dir, 0700, true);
            }
        }
        return $dir;
    }
}

if (!function_exists('pv_throttle_keys')) {
    function pv_throttle_keys($username)
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        // The account key starts with a hash of the username alone, so the Super Admin can lift
        // an account's block (pv_login_unlock) without knowing which IP address it came from.
        return [
            'acct' => pv_throttle_user_prefix($username) . '-' . hash('sha256', 'acct|' . $ip . '|' . strtolower(trim((string)$username))),
            'ip'   => hash('sha256', 'ip|' . $ip),
        ];
    }
}

if (!function_exists('pv_throttle_user_prefix')) {
    function pv_throttle_user_prefix($username)
    {
        return substr(hash('sha256', 'user|' . strtolower(trim((string)$username))), 0, 24);
    }
}

if (!function_exists('pv_login_unlock')) {
    /** Lift the failed-login block on a username (from every IP address). Returns how many blocks were cleared. */
    function pv_login_unlock($username)
    {
        $cleared = 0;
        foreach (glob(pv_throttle_dir() . '/' . pv_throttle_user_prefix($username) . '-*.json') ?: [] as $file) {
            if (@unlink($file)) {
                $cleared++;
            }
        }
        return $cleared;
    }
}

if (!function_exists('pv_throttle_read')) {
    function pv_throttle_read($key)
    {
        $file = pv_throttle_dir() . '/' . $key . '.json';
        $now = time();
        $times = [];
        if (is_file($file)) {
            $data = json_decode((string)@file_get_contents($file), true);
            if (is_array($data)) {
                foreach ($data as $t) {
                    if (is_int($t) && $t > $now - PV_LOGIN_WINDOW) {
                        $times[] = $t;
                    }
                }
            }
        }
        return $times;
    }
}

if (!function_exists('pv_login_blocked_for')) {
    /** Seconds until this username/IP may try again; 0 when not blocked. */
    function pv_login_blocked_for($username)
    {
        $keys = pv_throttle_keys($username);
        $wait = 0;
        foreach (['acct' => PV_LOGIN_MAX_PER_ACCOUNT, 'ip' => PV_LOGIN_MAX_PER_IP] as $k => $max) {
            $times = pv_throttle_read($keys[$k]);
            if (count($times) >= $max) {
                $wait = max($wait, min($times) + PV_LOGIN_WINDOW - time());
            }
        }
        return max(0, $wait);
    }
}

if (!function_exists('pv_login_failed')) {
    function pv_login_failed($username)
    {
        foreach (pv_throttle_keys($username) as $key) {
            $times = pv_throttle_read($key);
            $times[] = time();
            @file_put_contents(pv_throttle_dir() . '/' . $key . '.json', json_encode($times), LOCK_EX);
        }
    }
}

if (!function_exists('pv_login_succeeded')) {
    function pv_login_succeeded($username)
    {
        $keys = pv_throttle_keys($username);
        @unlink(pv_throttle_dir() . '/' . $keys['acct'] . '.json');
    }
}

if (!function_exists('pv_login_blocked_message')) {
    function pv_login_blocked_message($seconds)
    {
        $minutes = max(1, (int)ceil($seconds / 60));
        return "Too many failed login attempts. Please wait {$minutes} minute" . ($minutes > 1 ? 's' : '') . " and try again.";
    }
}

/* ------------------------------------------------------------------ */
/*  Sessions after login                                              */
/* ------------------------------------------------------------------ */

if (!function_exists('pv_begin_login_session')) {
    /** Call right after a successful login, before setting session values. */
    function pv_begin_login_session()
    {
        pv_session_start();
        session_regenerate_id(true);           // defeat session fixation
        unset($_SESSION['csrf_token']);        // fresh CSRF token for the new login
        unset($_SESSION['must_change_password']);
    }
}

/* ------------------------------------------------------------------ */
/*  Passwords                                                         */
/* ------------------------------------------------------------------ */

if (!function_exists('pv_is_weak_password')) {
    /**
     * True when $password is a default/guessable password: one of the system's
     * defaults, the user's own username/reg no/staff no, or shorter than 6 characters.
     * $identifiers: usernames / reg numbers / staff numbers belonging to the account.
     */
    function pv_is_weak_password($password, array $identifiers = [])
    {
        $p = strtolower(trim((string)$password));
        if (strlen($p) < 6) {
            return true;
        }
        $defaults = ['tempPassword123', '1234', 'a1234', '12345', '123456', '1234567', '12345678', 'password', 'password123', 'changeme'];
        foreach ($defaults as $d) {
            if ($p === strtolower($d)) {
                return true;
            }
        }
        foreach ($identifiers as $id) {
            if ($id !== null && $id !== '' && $p === strtolower(trim((string)$id))) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('pv_new_password_problem')) {
    /** Validation for a password a user is choosing. Returns an error message or ''. */
    function pv_new_password_problem($new, $confirm, array $identifiers = [])
    {
        if ($new !== $confirm) {
            return 'The new passwords do not match.';
        }
        if ($new !== trim($new)) {
            return 'The new password must not start or end with a space.';
        }
        if (strlen($new) < 8) {
            return 'The new password must be at least 8 characters long.';
        }
        if (pv_is_weak_password($new, $identifiers)) {
            return 'That password is too easy to guess (it matches a default password or your username / registration number). Please choose another.';
        }
        return '';
    }
}

/* ------------------------------------------------------------------ */
/*  Uploaded files                                                    */
/* ------------------------------------------------------------------ */

if (!function_exists('pv_file_url')) {
    /**
     * URL for an uploaded file stored as e.g. "assets/uploads/student_reports/x.pdf".
     * Student reports and source code go through the permission-checked file.php;
     * other uploads (past projects, guidelines) are linked directly. Returns an HTML-escaped URL.
     */
    function pv_file_url($path)
    {
        $root = defined('PROJECT_ROOT') ? PROJECT_ROOT : '/';
        $path = ltrim((string)$path, '/');
        if (preg_match('#^assets/uploads/(student_reports|student_source_code)/#', $path)) {
            $url = $root . 'file.php?f=' . rawurlencode($path);
        } else {
            $url = $root . $path;
        }
        return htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('pv_source_code_html')) {
    /** Largest accepted project report PDF, in megabytes. */
    define('PV_REPORT_MAX_MB', 10);

    /** True if a source_code_path value is a link (students now submit a link, not a ZIP). */
    function pv_is_code_link($value)
    {
        return (bool)preg_match('#^https?://#i', (string)$value);
    }

    /** Clean up a submitted source-code link; returns the link, or null if it is not a valid http(s) address. */
    function pv_clean_code_link($url)
    {
        $url = trim((string)$url);
        if ($url === '' || strlen($url) > 255 || !preg_match('#^https?://#i', $url) || preg_match('/[\s"\'<>\\\\`{}|^]/', $url)) {
            return null;
        }
        if (filter_var($url, FILTER_VALIDATE_URL) === false || !parse_url($url, PHP_URL_HOST)) {
            return null;
        }
        return $url;
    }

    /**
     * HTML for a student's source code: an "Open link" for a submitted link, a download for a ZIP
     * uploaded before links were introduced, or a note if that old ZIP has been removed from the server.
     */
    function pv_source_code_html($path, $class = '', $style = '')
    {
        $path = (string)$path;
        $attr = ($class !== '' ? ' class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '"' : '')
              . ($style !== '' ? ' style="' . htmlspecialchars($style, ENT_QUOTES, 'UTF-8') . '"' : '');
        if (pv_is_code_link($path)) {
            $host = (string)parse_url($path, PHP_URL_HOST);
            return '<a href="' . htmlspecialchars($path, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener noreferrer nofollow"' . $attr
                 . ' title="' . htmlspecialchars($path, ENT_QUOTES, 'UTF-8') . '"><i class="fas fa-link"></i> Open source code'
                 . ($host !== '' ? ' <small>(' . htmlspecialchars(preg_replace('/^www\./i', '', $host), ENT_QUOTES, 'UTF-8') . ')</small>' : '') . '</a>';
        }
        if (is_file(dirname(__DIR__) . '/' . ltrim($path, '/'))) {
            return '<a href="' . pv_file_url($path) . '" download' . $attr . '><i class="fas fa-file-zipper"></i> Download ZIP (old upload)</a>';
        }
        return '<span style="color: #64748b; font-size: 13px; font-style: italic;"><i class="fas fa-box-archive"></i> Old ZIP upload (removed from server)</span>';
    }
}

if (!function_exists('pv_random_code')) {
    /** Random code from a cryptographically secure source, without look-alike characters. */
    function pv_random_code($length = 8)
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $code = '';
        for ($i = 0; $i < $length; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        return $code;
    }
}

if (!function_exists('pv_role_home')) {
    /** Each role's dashboard, relative to the project root (used by the login page). */
    function pv_role_home($role)
    {
        $homes = [
            'stu'   => 'student/index.php',
            'dpc'   => 'department_project_coordinator/index.php',
            'hod'   => 'hod/index.php',
            'fpc'   => 'faculty_project_coordinator/index.php',
            'sup'   => 'supervisor/index.php',
            'admin' => 'super_admin/index.php',
            'lib'   => 'library/index.php',
            'ext'   => 'external_examiner/index.php',
            'guest' => 'library/guest_catalog.php',
        ];
        return $homes[$role] ?? null;
    }
}
