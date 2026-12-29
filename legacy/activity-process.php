<?php
/* Activity plans are kept for reading only (my-activities.php): work is now
   planned and reported on weekly-plans.php. Old links and forms land there. */
require_once __DIR__ . '/includes/config.php';
$_SESSION['notification'] = ['message' => 'Activity plans are now kept for reading only. Plan and report your work here instead.', 'type' => 'info'];
header('Location: weekly-plans', true, 303);
exit;
