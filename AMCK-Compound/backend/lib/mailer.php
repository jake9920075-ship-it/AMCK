<?php
declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

$autoload = __DIR__ . '/../vendor/autoload.php';

if (is_file($autoload)) {
    require_once $autoload;
} else {
    require_once __DIR__ . '/PHPMailer/src/Exception.php';
    require_once __DIR__ . '/PHPMailer/src/PHPMailer.php';
    require_once __DIR__ . '/PHPMailer/src/SMTP.php';
}

function sendMail(
    string $to,
    string $name,
    string $subject,
    string $html
): bool {
    $config = require __DIR__ . '/../config/mail.php';

    $mail = new PHPMailer(true);

    try {
        $mail->isSMTP();
        $mail->Host = $config['host'];
        $mail->SMTPAuth = true;
        $mail->Username = $config['username'];
        $mail->Password = $config['password'];
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = $config['port'];

        // Temporary debugging
        $mail->SMTPDebug = 2;
        $mail->Debugoutput = 'error_log';

        $mail->CharSet = 'UTF-8';

        $mail->setFrom(
            $config['from_email'],
            $config['from_name']
        );

        $mail->addAddress($to, $name);

        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body = $html;
        $mail->AltBody = strip_tags($html);

        $mail->send();

        error_log('AMCK EMAIL SUCCESS: ' . $to);

        return true;

    } catch (Exception $e) {
        error_log('AMCK EMAIL ERROR: ' . $mail->ErrorInfo);
        error_log('PHPMailer EXCEPTION: ' . $e->getMessage());

        return false;
    }
}

function sendReceipt(
    string $to,
    string $name,
    string $unitNumber,
    float $amount,
    string $dueDate,
    string $nextDue
): bool {

    $html = '<h2>Payment Receipt</h2>'
        . '<p>Hello ' . htmlspecialchars($name) . ',</p>'
        . '<p>We received your rent payment for <strong>Unit '
        . htmlspecialchars($unitNumber) . '</strong>.</p>'
        . '<p>Amount: <strong>PHP '
        . number_format($amount, 2) . '</strong><br>'
        . 'Covered due date: ' . htmlspecialchars($dueDate) . '<br>'
        . 'Next due date: ' . htmlspecialchars($nextDue) . '</p>'
        . '<p>Thank you! - AMCK Compound</p>';

    return sendMail(
        $to,
        $name,
        'Rent Payment Receipt - Unit ' . $unitNumber,
        $html
    );
}