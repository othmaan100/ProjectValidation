<?php
// One logout path for the whole system: index.php?logout clears the stored session,
// expires a library guest's temporary code, and destroys the PHP session.
header("Location: index.php?logout=1");
exit();
