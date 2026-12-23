<?php
// Same page as the system's other errors: branded, and readable on a phone.
require_once BASE_PATH . '/legacy/includes/error-page.php';
ims_render_error_page(404, 'Page not found', 'This page does not exist or has moved. Check the address, or go back to the home page.');
exit;
