<?php
/*
 * Copy this file to config.php on your hosting and fill in the real values.
 * config.php is listed in .gitignore, so it never goes to GitHub.
 */
return [
    // MySQL (InfinityFree control panel -> MySQL Databases)
    'db_host' => 'sqlXXX.byetcluster.com',
    'db_user' => 'if0_XXXXXXXX',
    'db_pass' => 'YOUR_DATABASE_PASSWORD',
    'db_name' => 'if0_XXXXXXXX_dorm_tracker',

    // Who gets an email for every new booking and viewing request
    'notify_emails'  => ['you@example.com', 'partner@example.com'],

    // The Gmail account that sends them, with an app password (myaccount.google.com/apppasswords), not its normal password
    'smtp_user' => 'you@gmail.com',
    'smtp_pass' => 'YOUR_APP_PASSWORD',

    // Or resend.com, used only when smtp_user is empty. Its onboarding@resend.dev address reaches only the account owner.
    'resend_api_key' => '',
    'mail_from'      => 'Dollar Dreams Dormitory <onboarding@resend.dev>',
    // No domain in Resend? Each extra person makes their own free account with that address, and their key goes here.
    'resend_keys'    => [],   // ['partner@example.com' => 're_THEIR_KEY']

    // Texts to guests (Bookings -> Send). Fill in A or B. Both empty = you send them by hand from your messages app.
    // A. From your own SIM: an Android phone with the app from sms-gate.app, Cloud Server on.
    'sms_phone_user' => '',
    'sms_phone_pass' => '',
    'sms_phone_sim'  => 0,    // phone with two SIMs: 1 or 2
    // B. Through semaphore.co
    'sms_api_key' => '',
    'sms_sender'  => '',   // empty = the default sender name on your Semaphore account (you need one approved)
];
