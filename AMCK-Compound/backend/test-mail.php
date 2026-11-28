<?php
require_once __DIR__ . '/lib/mailer.php';
echo sendMail('amckcompound@gmail.com', 'Test', 'AMCK test', '<p>Email Sent!</p>') ? 'Email sent' : 'Email failed';     