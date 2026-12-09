
<?php
// config/mail.php
// Configuration centralisée de la messagerie SMTP avec PHPMailer

return [
    // Expéditeur
    'from_email' => 'nvidiabencherif58688@gmail.com',
    'from_name'  => 'Scolarité — Université Djillali Liabes',
    'reply_to'   => 'nvidiabencherif58688@gmail.com',

    // Configuration SMTP Gmail
    'smtp' => [
        'host'       => 'smtp.gmail.com',
        'port'       => 587,
        'auth'       => true,
        'username'   => 'nvidiabencherif58688@gmail.com',
        'password'   => 'yrjcymqcrzxxxpvo',
        'encryption' => 'tls',
        'timeout'    => 20,
        'debug'      => 0,
    ],
];
