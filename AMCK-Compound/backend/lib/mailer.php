<?php
declare(strict_types=1);

function sendMail(
    string $to,
    string $name,
    string $subject,
    string $html
): bool {
    $config = require __DIR__ . '/../config/mail.php';

    if (empty($config['api_key']) || empty($config['from_email'])) {
    error_log('AMCK EMAIL ERROR: missing config -> '
        . 'api_key=' . (empty($config['api_key']) ? 'EMPTY' : 'ok')
        . ', from_email=' . (empty($config['from_email']) ? 'EMPTY' : 'ok'));
    return false;
}

    $payload = [
        'sender'      => [
            'name'  => $config['from_name'],
            'email' => $config['from_email'],
        ],
        'to'          => [['email' => $to, 'name' => $name !== '' ? $name : $to]],
        'subject'     => $subject,
        'htmlContent' => $html,
        'textContent' => strip_tags($html),
    ];

    $ch = curl_init('https://api.brevo.com/v3/smtp/email');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_HTTPHEADER     => [
            'accept: application/json',
            'content-type: application/json',
            'api-key: ' . $config['api_key'],
        ],
        CURLOPT_POSTFIELDS     => json_encode($payload),
    ]);

    $response = curl_exec($ch);
    $status   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    if ($response === false || $status < 200 || $status >= 300) {
        error_log("AMCK EMAIL ERROR: HTTP $status | $curlErr | " . (string) $response);
        return false;
    }

    error_log('AMCK EMAIL SUCCESS: ' . $to);
    return true;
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

    return sendMail($to, $name, 'Payment Receipt', $html);
}
