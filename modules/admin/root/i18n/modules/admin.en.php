<?php
declare(strict_types=1);

// Installed from modules/admin (v2).
return [
    'admin_title'           => 'Admin',
    'admin_dashboard'       => 'Dashboard',
    'admin_login_title'     => 'Sign in',
    'admin_login_button'    => 'Sign in',
    'admin_password_label'  => 'Password',
    'admin_logout'          => 'Sign out',
    'admin_no_pages'        => 'No admin pages are installed. Modules that need one add it here.',
    'admin_no_password_set' => 'No admin password is set yet. Generate one with:',
    'admin_error_password'  => 'Wrong password.',
    'admin_error_throttled' => 'Too many attempts. Wait a few minutes and try again.',
    'admin_error_csrf'      => 'Your session expired. Please try again.',
    'admin_error_logout_csrf' => 'You are still signed in: the sign-out form had expired (perhaps from another tab). Press Sign out again.',
    'admin_error_unavailable' => 'Sign-in is unavailable: the server cannot record login attempts. The site owner must make the _logs/ folder writable (see the server log). Trying again will not help until then.',
    'admin_prune_overdue'   => 'The contact-form retention sweep has not run for more than two days, so stored submissions are kept longer than your privacy policy says. Schedule it as a daily cron job:',
];
