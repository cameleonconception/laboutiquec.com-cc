<?php

use PHPMailer\PHPMailer\PHPMailer;

class MailTransport
{
    public static function configureSmtp(PHPMailer $mail): void
    {
        $mail->isSMTP();
        $mail->Host = 'smtp-relay.gmail.com';
        $mail->SMTPAuth = false;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = 587;
        $mail->setFrom('info@cameleonconception.com', 'Caméléon conception');
    }
}
