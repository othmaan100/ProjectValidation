<?php
// Password changes for every role go through the shared page, which applies the
// same rules everywhere (min. 8 characters, no default or guessable passwords).
header("Location: ../change_password.php");
exit();
