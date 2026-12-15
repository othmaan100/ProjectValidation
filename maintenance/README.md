# Maintenance scripts

One-off schema migrations and setup scripts, moved out of the web root for security.
They are blocked from the web (`.htaccess`) and excluded from the FTP deploy.

Run them from the command line only, e.g.:

    php maintenance/install_session_scoping.php

`sql/` holds legacy schema files kept for reference.
