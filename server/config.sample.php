<?php
// CREATE BY @KAMLESHMODZZ CHANNEL LINK @SRCWALA1
// cPanel/MySQL config sample.
// Is file ko copy karke "config.php" naam do aur apni details bharo.

return [
    // MySQL (cPanel)
    'DB_HOST' => 'localhost',
    'DB_PORT' => '3306',
    'DB_NAME' => 'cpaneluser_dbname',
    'DB_USER' => 'cpaneluser_dbuser',
    'DB_PASS' => 'your_db_password',

    // Panel owner (first install only)
    'OWNER_USERNAME' => 'admin',
    'OWNER_PASSWORD' => 'ChangeThis@123',
    'OWNER_NAME' => 'ADMIN',

    // Public URL (bot webhook ke liye important)
    'APP_BASE_URL' => 'https://yourdomain.com',
];
