<?php
declare(strict_types=1);

/**
 * Send an email using Brevo API.
 */
function sendMail(
    string $to,
    string $name,
    string $subject,
    string $html
): bool {
    $config = require __DIR__ . '/../config/mail.php';

    if (empty($config['api_key']) || empty($config['from_email'])) {
        error_log('AMCK EMAIL ERROR: Missing Brevo configuration.');
        return false;
    }

    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        error_log('AMCK EMAIL ERROR: Invalid recipient email.');
        return false;
    }

    if (!function_exists('curl_init')) {
        error_log('AMCK EMAIL ERROR: PHP cURL extension is unavailable.');
        return false;
    }

    $payload = [
        'sender' => [
            'name' => $config['from_name'],
            'email' => $config['from_email'],
        ],
        'to' => [[
            'email' => $to,
            'name' => $name !== '' ? $name : $to,
        ]],
        'subject' => $subject,
        'htmlContent' => $html,
        'textContent' => strip_tags($html),
    ];

    $jsonPayload = json_encode($payload);

    if ($jsonPayload === false) {
        error_log('AMCK EMAIL ERROR: JSON encoding failed.');
        return false;
    }

    $ch = curl_init('https://api.brevo.com/v3/smtp/email');

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => [
            'accept: application/json',
            'content-type: application/json',
            'api-key: ' . $config['api_key'],
        ],
        CURLOPT_POSTFIELDS => $jsonPayload,
    ]);

    $response = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);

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
 * Send payment receipt and tenant profile link together.
 */
function sendReceipt(
    string $to,
    string $name,
    string $unitNumber,
    float $amount,
    string $dueDate,
    string $paidOn,
    string $profileLink = ''
): bool {

    $safeName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
    $safeUnit = htmlspecialchars($unitNumber, ENT_QUOTES, 'UTF-8');
    $safeDue = htmlspecialchars($dueDate, ENT_QUOTES, 'UTF-8');
    $safePaid = htmlspecialchars($paidOn, ENT_QUOTES, 'UTF-8');

    $safeLink = htmlspecialchars($profileLink, ENT_QUOTES, 'UTF-8');

    $profileSection = '';

    if ($profileLink !== '') {
        $profileSection = '
            <div style="margin-top:25px;text-align:center;">
                <a href="' . $safeLink . '"
                   style="display:inline-block;background:#d94f7b;color:white;text-decoration:none;padding:13px 22px;border-radius:6px;font-weight:bold;">
                    View Tenant Profile
                </a>
                <p style="font-size:12px;color:#777;">
                    Please keep your tenant profile link private.
                </p>
            </div>
        ';
    }

    $html = '
        <div style="font-family:Arial,sans-serif;max-width:600px;margin:auto;padding:24px;color:#333;">

            <h2 style="color:#d94f7b;">AMCK COMPOUND</h2>

            <h3>Rent Payment Confirmation</h3>

            <p>Hello ' . $safeName . ',</p>

            <p>Your rent payment has been successfully recorded.</p>

            <div style="background:#f8f8f8;padding:20px;border-radius:8px;">

                <p><strong>Unit:</strong> ' . $safeUnit . '</p>

                <p><strong>Amount Paid:</strong> P' .
                    number_format($amount, 2) . '</p>

                <p><strong>Payment Date:</strong> ' . $safePaid . '</p>

                <p><strong>Due Date:</strong> ' . $safeDue . '</p>

                <p><strong>Payment Status:</strong>
                    <span style="color:green;font-weight:bold;">PAID</span>
                </p>

            </div>

            ' . $profileSection . '

            <p style="margin-top:25px;">Thank you for your payment!</p>

            <hr>

            <p style="font-size:12px;color:#777;">
                AMCK Compound - Apartment Management System
            </p>

            <p style="font-size:12px;color:#777;">
                427 Hera Drive, Olympia Park Subdivision,
                Brgy. Labas, City of Sta. Rosa, Laguna
            </p>

            <p>
                <a href="https://maps.app.goo.gl/kW2jzReWL1cGPWFx9">
                    View Location on Google Maps
                </a>
            </p>

        </div>
    ';

    return sendMail(
        $to,
        $name,
        'AMCK Compound - Rent Payment Receipt',
        $html
    );
}

/**
 * Send tenant profile link separately when needed.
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

            <p>Hello ' . $safeName . ',</p>

            <p>Your tenant profile for Unit ' . $safeUnit . ' is available.</p>

            <p>
                <a href="' . $safeLink . '"
                   style="display:inline-block;background:#d94f7b;color:white;text-decoration:none;padding:13px 22px;border-radius:6px;">
                    View Tenant Profile
                </a>
            </p>

            <p style="font-size:12px;color:#777;">
                Please keep this link private.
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
