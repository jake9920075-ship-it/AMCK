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

/**
 * Send the tenant profile link after successful rent payment.
 */
function sendTenantProfileLink(
    string $to,
    string $name,
    string $unitNumber,
    string $profileLink
): bool {
    $safeName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
    $safeUnit = htmlspecialchars($unitNumber, ENT_QUOTES, 'UTF-8');
    $safeLink = htmlspecialchars($profileLink, ENT_QUOTES, 'UTF-8');

    $html = '
        <div style="font-family:Arial,sans-serif;max-width:600px;margin:auto;padding:24px;color:#333;">
            <h2 style="color:#d94f7b;">AMCK COMPOUND</h2>

            <h3>https://maps.app.goo.gl/kW2jzReWL1cGPWFx9</h3>

            <p>Hello ' . $safeName . ',</p>

            <p>Your tenant profile for
            <strong>Unit ' . $safeUnit . '</strong>
            is available.</p>

            <p>427 Hera Drive, Olympia Park Subdivision, Brgy. Labas, City of Sta. Rosa, Laguna</p>

            <p style="margin:30px 0;">
                <a href="' . $safeLink . '"
                   style="display:inline-block;background:#d94f7b;color:#ffffff;text-decoration:none;padding:13px 22px;border-radius:6px;font-weight:bold;">
                    View Tenant Profile
                </a>
            </p>

            <p style="font-size:13px;color:#777;">
                Please keep this link private and do not share it with others.
            </p>

            <hr>

            <p style="font-size:12px;color:#777;">
                AMCK Compound - Tenant Portal
            </p>
        </div>
    ';

    return sendMail(
        $to,
        $name,
        'AMCK Compound - Your Tenant Profile',
        $html
    );
}
