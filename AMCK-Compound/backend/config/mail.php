
<?php
declare(strict_types=1);

return [
    'api_key'    => getenv('RESEND_API_KEY') ?: '',
    'from_email' => getenv('MAIL_FROM_EMAIL') ?: '',
    'from_name'  => getenv('MAIL_FROM_NAME') ?: 'AMCK Compound',
];
