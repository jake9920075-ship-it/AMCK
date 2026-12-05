<?php
declare(strict_types=1);

function sendMail(
    string $to,
    string $name,
    string $subject,
    string $html
): bool {
    $config = require __DIR__ . '/../config/mail.php';

    if (
        empty($config['api_key']) ||
        empty($config['from_email'])
    ) {
        error_log('AMCK EMAIL ERROR: Missing Brevo API key or sender email.');
        return false;
    }

    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        error_log('AMCK EMAIL ERROR: Invalid recipient email.');
        return false;
    }

    $payload = [
        'sender' => [
            'name'  => $config['from_name'],
            'email' => $config['from_email'],
        ],
        'to' => [[
            'email' => $to,
            'name'  => $name !== '' ? $name : $to,
        ]],
        'subject'     => $subject,
        'htmlContent' => $html,
        'textContent' => strip_tags($html),
    ];

    $jsonPayload = json_encode($payload);

    if ($jsonPayload === false) {
        error_log('AMCK EMAIL ERROR: Could not encode email payload.');
        return false;
    }

    $ch = curl_init('https://api.brevo.com/v3/smtp/email');

    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_HTTPHEADER     => [
            'accept: application/json',
            'content-type: application/json',
            'api-key: ' . $config['api_key'],
        ],
        CURLOPT_POSTFIELDS => $jsonPayload,
    ]);

    $response = curl_exec($ch);
    $status   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);

    curl_close($ch);

    if ($response === false || $status < 200 || $status >= 300) {
        error_log(
            'AMCK EMAIL ERROR: HTTP ' . $status .
            ' | ' . $curlErr .
            ' | ' . (string) $response
        );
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
    $safeName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
    $safeUnit = htmlspecialchars($unitNumber, ENT_QUOTES, 'UTF-8');
    $safeDue  = htmlspecialchars($dueDate, ENT_QUOTES, 'UTF-8');
    $safeNext = htmlspecialchars($nextDue, ENT_QUOTES, 'UTF-8');

    $html = '
        <div style="font-family:Arial,sans-serif;max-width:600px;margin:auto;padding:20px;">
            <h2 style="color:#d94f7b;">AMCK COMPOUND</h2>
            <h3>Payment Receipt</h3>

            <p>Hello ' . $safeName . ',</p>

            <p>We received your rent payment for
            <strong>Unit ' . $safeUnit . '</strong>.</p>

            <p>
                <strong>Amount Paid:</strong> PHP ' .
                number_format($amount, 2) . '<br>
                <strong>Covered Due Date:</strong> ' . $safeDue . '<br>
                <strong>Next Due Date:</strong> ' . $safeNext . '
            </p>

            <p>Thank you for your payment!</p>

            <hr>
            <p style="color:#777;font-size:12px;">
                AMCK Compound - Automated Payment Receipt
            </p>
        </div>
    ';

    return sendMail(
        $to,
        $name,
        'AMCK Compound - Payment Receipt',
        $html
    );
}
