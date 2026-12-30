<?php
/**
 * The university's time zone. Submission windows, deadlines and every timestamp shown in the
 * system use it, whatever the hosting server's own default is.
 */
if (!defined('PV_TIMEZONE')) {
    define('PV_TIMEZONE', 'Africa/Lagos');
    date_default_timezone_set(PV_TIMEZONE);
}
