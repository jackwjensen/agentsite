<?php
declare(strict_types=1);

// Installed from modules/admin (v2).
return [
    'admin_title'           => 'Administration',
    'admin_dashboard'       => 'Oversigt',
    'admin_login_title'     => 'Log ind',
    'admin_login_button'    => 'Log ind',
    'admin_password_label'  => 'Adgangskode',
    'admin_logout'          => 'Log ud',
    'admin_no_pages'        => 'Der er ingen admin-sider installeret. Moduler der har brug for en, tilføjer den her.',
    'admin_no_password_set' => 'Der er endnu ikke sat en adgangskode. Generér en med:',
    'admin_error_password'  => 'Forkert adgangskode.',
    'admin_error_throttled' => 'For mange forsøg. Vent et par minutter og prøv igen.',
    'admin_error_csrf'      => 'Din session udløb. Prøv venligst igen.',
    'admin_error_logout_csrf' => 'Du er stadig logget ind: log ud-formularen var udløbet (måske fra en anden fane). Tryk på Log ud igen.',
    'admin_error_unavailable' => 'Login er ikke muligt: serveren kan ikke registrere loginforsøg. Ejeren af sitet skal gøre mappen _logs/ skrivbar (se serverens log). Det hjælper ikke at prøve igen før da.',
    'admin_prune_overdue'   => 'Kontaktformularens oprydning har ikke kørt i mere end to dage, så gemte henvendelser opbevares længere end jeres privatlivspolitik siger. Sæt den op som et dagligt cron-job:',
];
