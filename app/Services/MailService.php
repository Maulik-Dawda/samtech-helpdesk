<?php

use PHPMailer\PHPMailer\PHPMailer;

class MailService
{
    /*
    |--------------------------------------------------------------------------
    | Build PHPMailer
    |--------------------------------------------------------------------------
    |
    | security = OTP, password reset and MFA recovery emails
    | ticket   = ticket creation, replies and status notifications
    |
    */

    private static function baseMailer(string $type = 'security'): PHPMailer
    {
        $mail = new PHPMailer(true);

        $mail->isSMTP();

        /*
        |--------------------------------------------------------------------------
        | SMTP Debugging
        |--------------------------------------------------------------------------
        |
        | MAIL_DEBUG=0 for production
        | MAIL_DEBUG=2 temporarily for troubleshooting
        |
        | Debug output is written only to the PHP error log.
        |
        */

        $mail->SMTPDebug = defined('MAIL_DEBUG')
            ? (int) MAIL_DEBUG
            : 0;

        $mail->Debugoutput = static function (
            string $message,
            int $level
        ): void {
            error_log(
                "SMTP Debug Level {$level}: {$message}"
            );
        };

        /*
        |--------------------------------------------------------------------------
        | Select Mailbox & Server Settings
        |--------------------------------------------------------------------------
        */

        if ($type === 'ticket') {
            $host = defined('TICKET_MAIL_HOST') ? TICKET_MAIL_HOST : (defined('MAIL_HOST') ? MAIL_HOST : '');
            $port = defined('TICKET_MAIL_PORT') ? (int) TICKET_MAIL_PORT : (defined('MAIL_PORT') ? (int) MAIL_PORT : 587);
            $encryption = defined('TICKET_MAIL_ENCRYPTION') ? TICKET_MAIL_ENCRYPTION : (defined('MAIL_ENCRYPTION') ? MAIL_ENCRYPTION : 'tls');
            $username = defined('TICKET_MAIL_USERNAME') ? TICKET_MAIL_USERNAME : MAIL_USERNAME;
            $password = defined('TICKET_MAIL_PASSWORD') ? TICKET_MAIL_PASSWORD : MAIL_PASSWORD;
            $fromEmail = defined('TICKET_FROM_EMAIL') ? TICKET_FROM_EMAIL : MAIL_FROM_EMAIL;
            $fromName = defined('TICKET_FROM_NAME') ? TICKET_FROM_NAME : MAIL_FROM_NAME;
        } else {
            $host = MAIL_HOST;
            $port = (int) MAIL_PORT;
            $encryption = defined('MAIL_ENCRYPTION') ? MAIL_ENCRYPTION : 'tls';
            $username = MAIL_USERNAME;
            $password = MAIL_PASSWORD;
            $fromEmail = MAIL_FROM_EMAIL;
            $fromName = MAIL_FROM_NAME;
        }

        $mail->Host = $host;
        $mail->Port = $port;
        $mail->SMTPAuth = true;

        $encLower = strtolower(trim((string) $encryption));
        if ($encLower === 'tls' || $encLower === 'starttls' || ($encLower === '' && $port === 587)) {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        } elseif ($encLower === 'ssl' || $encLower === 'smtps' || ($encLower === '' && $port === 465)) {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        } else {
            $mail->SMTPSecure = false;
            $mail->SMTPAutoTLS = false;
        }

        $mail->Username = $username;
        $mail->Password = $password;

        $mail->SMTPOptions = [
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true,
            ],
        ];

        /*
        |--------------------------------------------------------------------------
        | Message Configuration
        |--------------------------------------------------------------------------
        */

        $mail->CharSet = PHPMailer::CHARSET_UTF8;
        $mail->Encoding = PHPMailer::ENCODING_BASE64;
        $mail->isHTML(true);
        $mail->Timeout = 10; // Prevent 300s default hang causing 500 timeouts
        $mail->Timelimit = 15;

        $mail->setFrom(
            $fromEmail,
            $fromName
        );

        /*
        |--------------------------------------------------------------------------
        | Reply-To
        |--------------------------------------------------------------------------
        |
        | Ticket notification replies go to the helpdesk mailbox.
        |
        */

        if ($type === 'ticket') {
            $mail->addReplyTo(
                TICKET_FROM_EMAIL,
                TICKET_FROM_NAME
            );
        }

        /*
        |--------------------------------------------------------------------------
        | List-Unsubscribe Header Compliance (RFC 2369 & RFC 8058)
        |--------------------------------------------------------------------------
        */

        $unsubscribeEmail = ($type === 'ticket')
            ? (defined('TICKET_FROM_EMAIL') ? TICKET_FROM_EMAIL : 'support@samtech.co.ae')
            : (defined('MAIL_FROM_EMAIL') ? MAIL_FROM_EMAIL : 'no-reply@samtech.co.ae');

        $baseUrl = defined('BASE_URL') ? BASE_URL : 'https://helpdesk.samtech.co.ae';
        $unsubscribeUrl = rtrim($baseUrl, '/') . '/unsubscribe';

        $mail->addCustomHeader('List-Unsubscribe', "<mailto:{$unsubscribeEmail}?subject=unsubscribe>, <{$unsubscribeUrl}>");
        $mail->addCustomHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');

        /*
        |--------------------------------------------------------------------------
        | Hide PHPMailer Version
        |--------------------------------------------------------------------------
        */

        $mail->XMailer = 'Samtech Mail System';

        return $mail;
    }

    /*
    |--------------------------------------------------------------------------
    | Generic Send Method
    |--------------------------------------------------------------------------
    */

    public static string $lastError = '';
    private static ?PHPMailer $ticketMailer = null;

    private static function getTicketMailer(): PHPMailer
    {
        if (self::$ticketMailer === null) {
            self::$ticketMailer = self::baseMailer('ticket');
            self::$ticketMailer->SMTPKeepAlive = true;
            self::$ticketMailer->Timeout = 10;
        }
        return self::$ticketMailer;
    }

    public static function closeTicketMailer(): void
    {
        if (self::$ticketMailer !== null) {
            try {
                self::$ticketMailer->smtpClose();
            } catch (Throwable $e) {
                // ignore
            }
            self::$ticketMailer = null;
        }
    }

    private static function sendWithTicketMailer(
        string $to,
        string $subject,
        string $body
    ): bool {
        self::$lastError = '';

        try {
            $mail = self::getTicketMailer();
            $mail->clearAllRecipients();
            $mail->clearAttachments();
            $mail->clearCustomHeaders();

            $unsubscribeEmail = defined('TICKET_FROM_EMAIL') ? TICKET_FROM_EMAIL : 'support@samtech.co.ae';
            $baseUrl = defined('BASE_URL') ? BASE_URL : 'https://helpdesk.samtech.co.ae';
            $unsubscribeUrl = rtrim($baseUrl, '/') . '/unsubscribe';
            $mail->addCustomHeader('List-Unsubscribe', "<mailto:{$unsubscribeEmail}?subject=unsubscribe>, <{$unsubscribeUrl}>");
            $mail->addCustomHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');

            $mail->addAddress($to);
            $mail->Subject = $subject;
            $mail->Body = $body;
            $mail->AltBody = self::htmlToPlainText($body);

            $sent = $mail->send();
            if ($sent) {
                error_log("MailService: Email sent successfully | Recipient: {$to} | Subject: {$subject}");
                return true;
            }

            self::closeTicketMailer();
            return self::send($to, $subject, $body, 'ticket');
        } catch (Throwable $e) {
            self::closeTicketMailer();
            error_log("MailService keep-alive error: " . $e->getMessage() . ", retrying with fresh connection...");
            try {
                return self::send($to, $subject, $body, 'ticket');
            } catch (Throwable $e2) {
                error_log("MailService retry error: " . $e2->getMessage());
                return false;
            }
        }
    }

    public static function getLastError(): string
    {
        return self::$lastError;
    }

    public static function send(
        string $to,
        string $subject,
        string $body,
        string $type = 'security'
    ): bool {
        $mail = null;
        self::$lastError = '';

        try {
            if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
                self::$lastError = "Invalid recipient email address: {$to}";
                error_log(
                    "MailService: Invalid recipient email: {$to}"
                );

                return false;
            }

            $mail = self::baseMailer($type);

            $mail->addAddress($to);

            $mail->Subject = $subject;
            $mail->Body = $body;
            $mail->AltBody = self::htmlToPlainText($body);

            $sent = $mail->send();

            if ($sent) {
                error_log(
                    "MailService: Email sent successfully | " .
                        "Recipient: {$to} | Subject: {$subject}"
                );
            } else {
                if ($mail instanceof PHPMailer && !empty($mail->ErrorInfo)) {
                    self::$lastError = $mail->ErrorInfo;
                }
            }

            return $sent;
        } catch (Throwable $e) {
            $mailerError = '';

            if ($mail instanceof PHPMailer) {
                $mailerError = $mail->ErrorInfo;
            }

            self::$lastError = !empty($mailerError) ? $mailerError : $e->getMessage();

            error_log(
                "MailService Error | " .
                    "Recipient: {$to} | " .
                    "Subject: {$subject} | " .
                    "PHPMailer: {$mailerError} | " .
                    "Exception: {$e->getMessage()}"
            );

            return false;
        }
    }



    /*
    |--------------------------------------------------------------------------
    | Login OTP
    |--------------------------------------------------------------------------
    */

    public static function sendLoginOtp(
        string $to,
        $otp
    ): bool {
        $subject =
            "Your Samtech Helpdesk Login Verification Code";

        $body = self::otpTemplate(
            "Login Verification",
            "Use this verification code to securely complete your login.",
            $otp,
            "login"
        );

        return self::send(
            $to,
            $subject,
            $body,
            'security'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Forgot Password OTP
    |--------------------------------------------------------------------------
    */

    public static function sendForgotPasswordOtp(
        string $to,
        $otp
    ): bool {
        $subject =
            "Reset Your Samtech Helpdesk Password";

        $body = self::otpTemplate(
            "Password Reset",
            "Use this verification code to continue resetting your password.",
            $otp,
            "password"
        );

        return self::send(
            $to,
            $subject,
            $body,
            'security'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | MFA Recovery OTP
    |--------------------------------------------------------------------------
    */

    public static function sendMfaRecoveryOtp(
        string $to,
        $otp
    ): bool {
        $subject =
            "Samtech Helpdesk Authenticator Recovery Code";

        $body = self::otpTemplate(
            "Authenticator Recovery",
            "Use this verification code to recover access to your authenticator setup.",
            $otp,
            "recovery"
        );

        return self::send(
            $to,
            $subject,
            $body,
            'security'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Password Change Notification
    |--------------------------------------------------------------------------
    */



    public static function sendPasswordChangedNotification(
        string $to,
        string $fullName,
        string $ipAddress = '',
        string $userAgent = ''
    ): bool {

        $subject = "Your Samtech Helpdesk Password Has Been Changed";

        $body = self::passwordChangedTemplate(
            $fullName,
            $ipAddress,
            $userAgent
        );

        return self::send(
            $to,
            $subject,
            $body,
            'security'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Ticket Notification
    |--------------------------------------------------------------------------
    */

    public static function sendTicketMail(
        string $to,
        string $subject,
        string $message
    ): bool {
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            self::$lastError = "Invalid recipient email address: {$to}";
            return false;
        }

        $body = self::ticketTemplate(
            $subject,
            $message
        );

        return self::sendWithTicketMailer(
            $to,
            $subject,
            $body
        );
    }

    public static function sendTicketReplyMail(
        string $to,
        string $subject,
        string $recipientName,
        string $introText,
        string $replyMessage,
        array $ticketDetails,
        string $actionUrl
    ): bool {
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            self::$lastError = "Invalid recipient email address: {$to}";
            return false;
        }

        $body = self::ticketReplyTemplate(
            $subject,
            $recipientName,
            $introText,
            $replyMessage,
            $ticketDetails,
            $actionUrl
        );

        return self::sendWithTicketMailer(
            $to,
            $subject,
            $body
        );
    }

    /*
    |--------------------------------------------------------------------------
    | HTML to Plain Text
    |--------------------------------------------------------------------------
    */

    private static function htmlToPlainText(
        string $html
    ): string {
        $html = preg_replace(
            '/<\s*br\s*\/?>/i',
            "\n",
            $html
        );

        $html = preg_replace(
            '/<\/p>/i',
            "\n\n",
            $html
        );

        $html = preg_replace(
            '/<\/div>/i',
            "\n",
            $html
        );

        $html = preg_replace(
            '/<\/td>/i',
            " ",
            $html
        );

        $text = strip_tags($html);

        $text = html_entity_decode(
            $text,
            ENT_QUOTES | ENT_HTML5,
            'UTF-8'
        );

        $text = preg_replace(
            "/[ \t]+/",
            " ",
            $text
        );

        $text = preg_replace(
            "/\n{3,}/",
            "\n\n",
            $text
        );

        return trim($text);
    }

    /*
    |--------------------------------------------------------------------------
    | OTP Email Template
    |--------------------------------------------------------------------------
    */

    private static function otpTemplate(
        string $title,
        string $message,
        $otp,
        string $type = 'login'
    ): string {
        $safeTitle = htmlspecialchars(
            $title,
            ENT_QUOTES,
            'UTF-8'
        );

        $safeMessage = htmlspecialchars(
            $message,
            ENT_QUOTES,
            'UTF-8'
        );

        $safeOtp = htmlspecialchars(
            (string) $otp,
            ENT_QUOTES,
            'UTF-8'
        );

        $expiryMinutes = defined('OTP_EXPIRY_MINUTES')
            ? (int) OTP_EXPIRY_MINUTES
            : 5;

        $safeBaseUrl = htmlspecialchars(
            BASE_URL,
            ENT_QUOTES,
            'UTF-8'
        );

        $preheader = match ($type) {
            'password' =>
            "Use this code to reset your Samtech Helpdesk password.",
            'recovery' =>
            "Use this code to recover your authenticator access.",
            default =>
            "Use this code to securely complete your login."
        };

        $safePreheader = htmlspecialchars(
            $preheader,
            ENT_QUOTES,
            'UTF-8'
        );

        return '
        <!DOCTYPE html>
        <html lang="en">

        <head>
            <meta charset="UTF-8">
            <meta
                name="viewport"
                content="width=device-width, initial-scale=1.0"
            >

            <title>' . $safeTitle . '</title>
        </head>

        <body
            style="
                margin:0;
                padding:0;
                background:#f3f6f1;
                font-family:Arial,Helvetica,sans-serif;
                color:#111827;
            "
        >

            <div
                style="
                    display:none;
                    max-height:0;
                    overflow:hidden;
                    opacity:0;
                    color:transparent;
                "
            >
                ' . $safePreheader . '
            </div>

            <table
                role="presentation"
                width="100%"
                cellspacing="0"
                cellpadding="0"
                border="0"
                style="
                    width:100%;
                    background:#f3f6f1;
                    padding:28px 12px;
                "
            >

                <tr>
                    <td align="center">

                        <table
                            role="presentation"
                            width="100%"
                            cellspacing="0"
                            cellpadding="0"
                            border="0"
                            style="
                                width:100%;
                                max-width:580px;
                                background:#ffffff;
                                border:1px solid #e5e7eb;
                                border-radius:18px;
                                overflow:hidden;
                                box-shadow:0 12px 34px rgba(15,23,42,.08);
                            "
                        >

                            <tr>
                                <td
                                    style="
                                        height:6px;
                                        background:#b1e96f;
                                        font-size:0;
                                        line-height:0;
                                    "
                                >
                                    &nbsp;
                                </td>
                            </tr>

                            <tr>
                                <td
                                    align="center"
                                    style="
                                        padding:28px 28px 20px;
                                        background:#111827;
                                    "
                                >

                                    <img
    src="' . htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8') . '/assets/images/samtech-icon.png"
    alt="Samtech"
    width="52"
    height="52"
    style="
        display:block;
        width:52px;
        height:52px;
        border-radius:12px;
    "
>


                                    <div
                                        style="
                                            color:#ffffff;
                                            font-size:23px;
                                            line-height:30px;
                                            font-weight:800;
                                        "
                                    >
                                        Samtech Verification
                                    </div>

                                    <div
                                        style="
                                            color:#cbd5e1;
                                            font-size:13px;
                                            line-height:20px;
                                            margin-top:5px;
                                        "
                                    >
                                        Secure access to Samtech Helpdesk
                                    </div>

                                </td>
                            </tr>

                            <tr>
                                <td
                                    align="center"
                                    style="
                                        padding:34px 30px 20px;
                                    "
                                >

                                    <h1
                                        style="
                                            margin:0;
                                            color:#111827;
                                            font-size:24px;
                                            line-height:32px;
                                            font-weight:800;
                                        "
                                    >
                                        ' . $safeTitle . '
                                    </h1>

                                    <p
                                        style="
                                            margin:12px auto 0;
                                            max-width:430px;
                                            color:#4b5563;
                                            font-size:15px;
                                            line-height:24px;
                                        "
                                    >
                                        ' . $safeMessage . '
                                    </p>

                                </td>
                            </tr>

                            <tr>
                                <td
                                    align="center"
                                    style="
                                        padding:4px 30px 22px;
                                    "
                                >

                                    <table
                                        role="presentation"
                                        cellspacing="0"
                                        cellpadding="0"
                                        border="0"
                                        style="
                                            margin:0 auto;
                                        "
                                    >

                                        <tr>
                                            <td
                                                align="center"
                                                style="
                                                    background:#effbdc;
                                                    border:1px solid #c9ee9c;
                                                    border-radius:14px;
                                                    padding:18px 26px;
                                                    color:#111827;
                                                    font-size:32px;
                                                    line-height:38px;
                                                    font-weight:900;
                                                    letter-spacing:8px;
                                                "
                                            >
                                                ' . $safeOtp . '
                                            </td>
                                        </tr>

                                    </table>

                                </td>
                            </tr>

                            <tr>
                                <td
                                    align="center"
                                    style="
                                        padding:0 30px 30px;
                                    "
                                >

                                    <table
                                        role="presentation"
                                        width="100%"
                                        cellspacing="0"
                                        cellpadding="0"
                                        border="0"
                                        style="
                                            width:100%;
                                            background:#f8fafc;
                                            border:1px solid #e5e7eb;
                                            border-radius:12px;
                                        "
                                    >

                                        <tr>
                                            <td
                                                style="
                                                    padding:16px 18px;
                                                    color:#475569;
                                                    font-size:13px;
                                                    line-height:21px;
                                                    text-align:center;
                                                "
                                            >
                                                This verification code expires in
                                                <strong style="color:#111827;">
                                                    ' . $expiryMinutes . ' minutes
                                                </strong>.
                                                <br>
                                                Samtech representatives will never ask
                                                you to share this code.
                                            </td>
                                        </tr>

                                    </table>

                                    <p
                                        style="
                                            margin:20px 0 0;
                                            color:#64748b;
                                            font-size:12px;
                                            line-height:20px;
                                        "
                                    >
                                        If you did not request this verification code,
                                        no action is required.
                                    </p>

                                </td>
                            </tr>

                            <tr>
                                <td
                                    align="center"
                                    style="
                                        padding:19px 26px;
                                        background:#f8fafc;
                                        border-top:1px solid #e5e7eb;
                                    "
                                >

                                    <div
                                        style="
                                            color:#475569;
                                            font-size:12px;
                                            line-height:20px;
                                        "
                                    >
                                        Samtech Helpdesk Security Notification
                                    </div>

                                    <div
                                        style="
                                            margin-top:4px;
                                            color:#94a3b8;
                                            font-size:11px;
                                            line-height:18px;
                                        "
                                    >
                                        © ' . date('Y') . '
                                        Samtech Solutions. All rights reserved.
                                    </div>

                                    <div
                                        style="
                                            margin-top:6px;
                                            font-size:11px;
                                            line-height:18px;
                                        "
                                    >
                                        <a
                                            href="' . $safeBaseUrl . '"
                                            style="
                                                color:#4f772d;
                                                text-decoration:none;
                                            "
                                        >
                                            Open Samtech Helpdesk
                                        </a>
                                    </div>

                                </td>
                            </tr>

                        </table>

                    </td>
                </tr>

            </table>

        </body>
        </html>';
    }

    /*
    |--------------------------------------------------------------------------
    | Ticket Email Template
    |--------------------------------------------------------------------------
    */

    private static function ticketTemplate(
        string $title,
        string $message
    ): string {
        $safeTitle = htmlspecialchars(
            $title,
            ENT_QUOTES,
            'UTF-8'
        );

        $safeBaseUrl = htmlspecialchars(
            BASE_URL,
            ENT_QUOTES,
            'UTF-8'
        );

        $safeMessage = nl2br(
            htmlspecialchars(
                $message,
                ENT_QUOTES,
                'UTF-8'
            )
        );

        return '
        <!DOCTYPE html>
        <html lang="en">

        <head>
            <meta charset="UTF-8">
            <meta
                name="viewport"
                content="width=device-width, initial-scale=1.0"
            >

            <title>' . $safeTitle . '</title>
        </head>

        <body
            style="
                margin:0;
                padding:0;
                background:#f3f6f1;
                font-family:Arial,Helvetica,sans-serif;
                color:#111827;
            "
        >

            <div
                style="
                    display:none;
                    max-height:0;
                    overflow:hidden;
                    opacity:0;
                    color:transparent;
                "
            >
                A new update is available in Samtech Helpdesk.
            </div>

            <table
                role="presentation"
                width="100%"
                cellspacing="0"
                cellpadding="0"
                border="0"
                style="
                    width:100%;
                    background:#f3f6f1;
                    padding:28px 12px;
                "
            >

                <tr>
                    <td align="center">

                        <table
                            role="presentation"
                            width="100%"
                            cellspacing="0"
                            cellpadding="0"
                            border="0"
                            style="
                                width:100%;
                                max-width:640px;
                                background:#ffffff;
                                border:1px solid #e5e7eb;
                                border-radius:18px;
                                overflow:hidden;
                                box-shadow:0 12px 34px rgba(15,23,42,.08);
                            "
                        >

                            <tr>
                                <td
                                    style="
                                        height:6px;
                                        background:#b1e96f;
                                        font-size:0;
                                        line-height:0;
                                    "
                                >
                                    &nbsp;
                                </td>
                            </tr>

                            <tr>
                                <td
                                    style="
                                        padding:26px 30px;
                                        background:#111827;
                                    "
                                >

                                    <table
                                        role="presentation"
                                        width="100%"
                                        cellspacing="0"
                                        cellpadding="0"
                                        border="0"
                                    >

                                        <tr>
                                            <td
                                                width="58"
                                                valign="middle"
                                            >

                                                <img
    src="' . htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8') . '/assets/images/samtech-icon.png"
    alt="Samtech"
    width="52"
    height="52"
    style="
        display:block;
        width:52px;
        height:52px;
        border-radius:12px;
    "
>

                                            </td>

                                            <td
                                                valign="middle"
                                                style="
                                                    padding-left:12px;
                                                "
                                            >

                                                <div
                                                    style="
                                                        color:#ffffff;
                                                        font-size:22px;
                                                        line-height:29px;
                                                        font-weight:800;
                                                    "
                                                >
                                                    Samtech Helpdesk
                                                </div>

                                                <div
                                                    style="
                                                        color:#cbd5e1;
                                                        font-size:12px;
                                                        line-height:19px;
                                                        margin-top:3px;
                                                    "
                                                >
                                                    Support ticket notification
                                                </div>

                                            </td>
                                        </tr>

                                    </table>

                                </td>
                            </tr>

                            <tr>
                                <td
                                    style="
                                        padding:32px 30px 20px;
                                    "
                                >

                                    <div
                                        style="
                                            display:inline-block;
                                            padding:6px 11px;
                                            border-radius:999px;
                                            background:#effbdc;
                                            color:#4f772d;
                                            font-size:11px;
                                            line-height:16px;
                                            font-weight:800;
                                            text-transform:uppercase;
                                            letter-spacing:.06em;
                                        "
                                    >
                                        Ticket Notification
                                    </div>

                                    <h1
                                        style="
                                            margin:14px 0 0;
                                            color:#111827;
                                            font-size:23px;
                                            line-height:32px;
                                            font-weight:800;
                                        "
                                    >
                                        ' . $safeTitle . '
                                    </h1>

                                </td>
                            </tr>

                            <tr>
                                <td
                                    style="
                                        padding:0 30px 26px;
                                    "
                                >

                                    <table
                                        role="presentation"
                                        width="100%"
                                        cellspacing="0"
                                        cellpadding="0"
                                        border="0"
                                        style="
                                            width:100%;
                                            background:#f8fafc;
                                            border:1px solid #e5e7eb;
                                            border-radius:14px;
                                        "
                                    >

                                        <tr>
                                            <td
                                                style="
                                                    padding:22px;
                                                    color:#334155;
                                                    font-size:14px;
                                                    line-height:23px;
                                                    word-break:break-word;
                                                "
                                            >
                                                ' . $safeMessage . '
                                            </td>
                                        </tr>

                                    </table>

                                </td>
                            </tr>

                            <tr>
                                <td
                                    align="center"
                                    style="
                                        padding:0 30px 34px;
                                    "
                                >

                                    <table
                                        role="presentation"
                                        cellspacing="0"
                                        cellpadding="0"
                                        border="0"
                                    >

                                        <tr>
                                            <td
                                                align="center"
                                                bgcolor="#b1e96f"
                                                style="
                                                    border-radius:10px;
                                                "
                                            >

                                                <a
                                                    href="' . $safeBaseUrl . '"
                                                    style="
                                                        display:inline-block;
                                                        padding:13px 24px;
                                                        color:#111827;
                                                        font-size:14px;
                                                        line-height:20px;
                                                        font-weight:800;
                                                        text-decoration:none;
                                                        border-radius:10px;
                                                    "
                                                >
                                                    Open Samtech Helpdesk
                                                </a>

                                            </td>
                                        </tr>

                                    </table>

                                </td>
                            </tr>

                            <tr>
                                <td
                                    align="center"
                                    style="
                                        padding:19px 26px;
                                        background:#f8fafc;
                                        border-top:1px solid #e5e7eb;
                                    "
                                >

                                    <div
                                        style="
                                            color:#475569;
                                            font-size:12px;
                                            line-height:20px;
                                        "
                                    >
                                        This is an automated notification from
                                        Samtech Helpdesk.
                                    </div>

                                    <div
                                        style="
                                            margin-top:5px;
                                            color:#94a3b8;
                                            font-size:11px;
                                            line-height:18px;
                                        "
                                    >
                                        Reply to this email to contact the
                                        Samtech Helpdesk mailbox.
                                    </div>

                                    <div
                                        style="
                                            margin-top:5px;
                                            color:#94a3b8;
                                            font-size:11px;
                                            line-height:18px;
                                        "
                                    >
                                        © ' . date('Y') . '
                                        Samtech Solutions. All rights reserved.
                                    </div>

                                </td>
                            </tr>

                        </table>

                    </td>
                </tr>

            </table>

        </body>
        </html>';
    }

    private static function ticketReplyTemplate(
        string $subject,
        string $recipientName,
        string $introText,
        string $replyMessage,
        array $ticketDetails,
        string $actionUrl
    ): string {
        $safeSubject = htmlspecialchars($subject, ENT_QUOTES, 'UTF-8');
        $safeRecipientName = htmlspecialchars($recipientName, ENT_QUOTES, 'UTF-8');
        $safeIntroText = htmlspecialchars($introText, ENT_QUOTES, 'UTF-8');
        $safeReplyMessage = nl2br(htmlspecialchars($replyMessage, ENT_QUOTES, 'UTF-8'));
        $safeActionUrl = htmlspecialchars($actionUrl, ENT_QUOTES, 'UTF-8');

        $safeTicketNo = htmlspecialchars($ticketDetails['ticket_no'] ?? '-', ENT_QUOTES, 'UTF-8');
        $safeTicketSubject = htmlspecialchars($ticketDetails['subject'] ?? '-', ENT_QUOTES, 'UTF-8');
        $safeRepliedBy = htmlspecialchars($ticketDetails['replied_by'] ?? '-', ENT_QUOTES, 'UTF-8');
        $safeStatus = htmlspecialchars($ticketDetails['status'] ?? '-', ENT_QUOTES, 'UTF-8');
        $safeOrganization = !empty($ticketDetails['organization']) && $ticketDetails['organization'] !== '-' ? htmlspecialchars($ticketDetails['organization'], ENT_QUOTES, 'UTF-8') : '';
        $safeBranch = !empty($ticketDetails['branch']) && $ticketDetails['branch'] !== '-' ? htmlspecialchars($ticketDetails['branch'], ENT_QUOTES, 'UTF-8') : '';

        $detailsRows = '
            <tr>
                <td style="padding:10px 16px; border-bottom:1px solid #e5e7eb; font-size:13px; color:#64748b; font-weight:600; width:35%;">Ticket Number</td>
                <td style="padding:10px 16px; border-bottom:1px solid #e5e7eb; font-size:13px; color:#111827; font-weight:700;">' . $safeTicketNo . '</td>
            </tr>
            <tr>
                <td style="padding:10px 16px; border-bottom:1px solid #e5e7eb; font-size:13px; color:#64748b; font-weight:600;">Subject</td>
                <td style="padding:10px 16px; border-bottom:1px solid #e5e7eb; font-size:13px; color:#111827; font-weight:600;">' . $safeTicketSubject . '</td>
            </tr>
            <tr>
                <td style="padding:10px 16px; border-bottom:1px solid #e5e7eb; font-size:13px; color:#64748b; font-weight:600;">Replied By</td>
                <td style="padding:10px 16px; border-bottom:1px solid #e5e7eb; font-size:13px; color:#111827; font-weight:600;">' . $safeRepliedBy . '</td>
            </tr>
            <tr>
                <td style="padding:10px 16px; ' . (!empty($safeOrganization) || !empty($safeBranch) ? 'border-bottom:1px solid #e5e7eb;' : '') . ' font-size:13px; color:#64748b; font-weight:600;">Current Status</td>
                <td style="padding:10px 16px; ' . (!empty($safeOrganization) || !empty($safeBranch) ? 'border-bottom:1px solid #e5e7eb;' : '') . ' font-size:13px; color:#111827; font-weight:600;">' . $safeStatus . '</td>
            </tr>';

        if (!empty($safeOrganization)) {
            $detailsRows .= '
            <tr>
                <td style="padding:10px 16px; ' . (!empty($safeBranch) ? 'border-bottom:1px solid #e5e7eb;' : '') . ' font-size:13px; color:#64748b; font-weight:600;">Organization</td>
                <td style="padding:10px 16px; ' . (!empty($safeBranch) ? 'border-bottom:1px solid #e5e7eb;' : '') . ' font-size:13px; color:#111827; font-weight:600;">' . $safeOrganization . '</td>
            </tr>';
        }

        if (!empty($safeBranch)) {
            $detailsRows .= '
            <tr>
                <td style="padding:10px 16px; font-size:13px; color:#64748b; font-weight:600;">Branch</td>
                <td style="padding:10px 16px; font-size:13px; color:#111827; font-weight:600;">' . $safeBranch . '</td>
            </tr>';
        }

        return '
        <!DOCTYPE html>
        <html lang="en">
        <head>
            <meta charset="UTF-8">
            <meta name="viewport" content="width=device-width, initial-scale=1.0">
            <title>' . $safeSubject . '</title>
        </head>
        <body style="margin:0; padding:0; background:#f3f6f1; font-family:Arial,Helvetica,sans-serif; color:#111827;">
            <div style="display:none; max-height:0; overflow:hidden; opacity:0; color:transparent;">
                New reply on ticket ' . $safeTicketNo . '
            </div>
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="width:100%; background:#f3f6f1; padding:28px 12px;">
                <tr>
                    <td align="center">
                        <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="width:100%; max-width:640px; background:#ffffff; border:1px solid #e5e7eb; border-radius:18px; overflow:hidden; box-shadow:0 12px 34px rgba(15,23,42,.08);">
                            <tr>
                                <td style="height:6px; background:#b1e96f; font-size:0; line-height:0;">&nbsp;</td>
                            </tr>
                            <tr>
                                <td style="padding:26px 30px; background:#111827;">
                                    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0">
                                        <tr>
                                            <td width="58" valign="middle">
                                                <img src="' . htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8') . '/assets/images/samtech-icon.png" alt="Samtech" width="52" height="52" style="display:block; width:52px; height:52px; border-radius:12px;">
                                            </td>
                                            <td valign="middle" style="padding-left:12px;">
                                                <div style="color:#ffffff; font-size:22px; line-height:29px; font-weight:800;">Samtech Helpdesk</div>
                                                <div style="color:#cbd5e1; font-size:12px; line-height:19px; margin-top:3px;">Ticket Reply Notification</div>
                                            </td>
                                        </tr>
                                    </table>
                                </td>
                            </tr>
                            <tr>
                                <td style="padding:32px 30px 24px;">

                                    <!-- 1. FIRST: REPLY MESSAGE IN MINOR FONTS -->
                                    <div style="margin-bottom:26px;">
                                        <div style="font-size:11px; font-weight:800; color:#4f772d; text-transform:uppercase; letter-spacing:.06em; margin-bottom:8px;">
                                            Reply Message:
                                        </div>
                                        <div style="background:#f8fafc; border:1px solid #e2e8f0; border-left:4px solid #b1e96f; border-radius:8px; padding:16px 18px; font-size:13px; line-height:21px; color:#475569; font-family:Arial,Helvetica,sans-serif; word-break:break-word;">
                                            ' . $safeReplyMessage . '
                                        </div>
                                    </div>

                                    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin-bottom:24px;">
                                        <tr>
                                            <td style="border-top:1px dashed #e2e8f0; font-size:0; line-height:0; height:1px;">&nbsp;</td>
                                        </tr>
                                    </table>

                                    <!-- 2. THEN: OTHER DETAILS OF TICKET -->
                                    <div style="margin-bottom:16px;">
                                        <p style="margin:0 0 14px; color:#111827; font-size:15px; line-height:22px;">
                                            Hello <strong>' . $safeRecipientName . '</strong>,
                                        </p>
                                        <p style="margin:0 0 16px; color:#4b5563; font-size:14px; line-height:22px;">
                                            ' . $safeIntroText . '
                                        </p>
                                    </div>

                                    <div style="font-size:14px; font-weight:800; color:#111827; margin-bottom:10px;">
                                        Ticket Details
                                    </div>

                                    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="width:100%; background:#f8fafc; border:1px solid #e5e7eb; border-radius:12px; overflow:hidden;">
                                        ' . $detailsRows . '
                                    </table>

                                </td>
                            </tr>
                            <tr>
                                <td align="center" style="padding:0 30px 34px;">
                                    <table role="presentation" cellspacing="0" cellpadding="0" border="0">
                                        <tr>
                                            <td align="center" bgcolor="#b1e96f" style="border-radius:10px;">
                                                <a href="' . $safeActionUrl . '" style="display:inline-block; padding:13px 24px; color:#111827; font-size:14px; line-height:20px; font-weight:800; text-decoration:none; border-radius:10px;">
                                                    View Ticket Details
                                                </a>
                                            </td>
                                        </tr>
                                    </table>
                                </td>
                            </tr>
                            <tr>
                                <td align="center" style="padding:19px 26px; background:#f8fafc; border-top:1px solid #e5e7eb;">
                                    <div style="color:#475569; font-size:12px; line-height:20px;">
                                        This is an automated notification from Samtech Helpdesk.
                                    </div>
                                    <div style="margin-top:5px; color:#94a3b8; font-size:11px; line-height:18px;">
                                        Reply to this email to contact the Samtech Helpdesk mailbox.
                                    </div>
                                    <div style="margin-top:5px; color:#94a3b8; font-size:11px; line-height:18px;">
                                        © ' . date('Y') . ' Samtech Solutions. All rights reserved.
                                    </div>
                                </td>
                            </tr>
                        </table>
                    </td>
                </tr>
            </table>
        </body>
        </html>';
    }

    private static function passwordChangedTemplate(
        string $fullName,
        string $ipAddress,
        string $userAgent
    ): string {

        $safeName = htmlspecialchars($fullName, ENT_QUOTES, 'UTF-8');
        $safeIp = htmlspecialchars($ipAddress, ENT_QUOTES, 'UTF-8');
        $safeAgent = htmlspecialchars($userAgent, ENT_QUOTES, 'UTF-8');

        return '
    <!DOCTYPE html>
    <html>
    <body style="margin:0;padding:0;background:#f3f6f1;font-family:Arial,sans-serif;">

        <table width="100%" cellpadding="0" cellspacing="0" style="padding:30px;background:#f3f6f1;">
            <tr>
                <td align="center">

                    <table width="600" cellpadding="0" cellspacing="0"
                        style="background:#fff;border-radius:16px;border:1px solid #e5e7eb;overflow:hidden;">

                        <tr>
                            <td style="background:#111827;padding:30px;text-align:center;">

                                <img
                                    src="' . BASE_URL . '/assets/images/samtech-icon.png"
                                    width="54"
                                    alt="Samtech">

                                <h2 style="color:#fff;margin:15px 0 0;">
                                    Password Changed Successfully
                                </h2>

                            </td>
                        </tr>

                        <tr>

                            <td style="padding:35px;">

                                <p>Hello <strong>' . $safeName . '</strong>,</p>

                                <p>
                                    This email confirms that the password for your
                                    <strong>Samtech Helpdesk</strong> account
                                    has been changed successfully.
                                </p>

                                <table
                                    width="100%"
                                    cellpadding="10"
                                    style="background:#f8fafc;border:1px solid #e5e7eb;border-radius:10px;">

                                    <tr>
                                        <td><strong>Date & Time</strong></td>
                                        <td>' . date('d M Y h:i A') . '</td>
                                    </tr>

                                    <tr>
                                        <td><strong>IP Address</strong></td>
                                        <td>' . $safeIp . '</td>
                                    </tr>

                                    <tr>
                                        <td><strong>Browser</strong></td>
                                        <td>' . $safeAgent . '</td>
                                    </tr>

                                </table>

                                <p style="margin-top:30px;">

                                    If you made this change, you can safely ignore this email.

                                </p>

                                <p style="color:#dc2626;font-weight:bold;">

                                    If you did NOT change your password,
                                    please contact your system administrator
                                    immediately.

                                </p>

                            </td>

                        </tr>

                        <tr>

                            <td
                                style="padding:20px;text-align:center;background:#f8fafc;border-top:1px solid #e5e7eb;">

                                © ' . date('Y') . ' Samtech Solutions

                            </td>

                        </tr>

                    </table>

                </td>

            </tr>

        </table>

    </body>
    </html>';
    }
}
