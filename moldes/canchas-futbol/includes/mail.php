<?php
/**
 * Configuración SMTP (Gmail) y envío de emails con PHPMailer.
 *
 * MAIL_USER / MAIL_PASS viven en includes/secrets.php (no versionado), que ya
 * cargó db.php. MAIL_PASS es una "Contraseña de aplicación" de Gmail.
 * Si están vacíos no se envía nada, pero las reservas se siguen creando.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/motor.php';

/* ---------------- Configuración SMTP ---------------- */
define('MAIL_HOST',      'smtp.gmail.com');
define('MAIL_PORT',      587);
if (!defined('MAIL_USER')) define('MAIL_USER', '');
if (!defined('MAIL_PASS')) define('MAIL_PASS', '');
define('MAIL_FROM_NAME', (string) cfg('identidad.nombre', 'Reservas'));

/* ---------------- Carga de PHPMailer ---------------- */
$__pm_loaded = false;
$__autoload = __DIR__ . '/../vendor/autoload.php';
if (is_file($__autoload)) {
    require_once $__autoload;
    $__pm_loaded = class_exists(\PHPMailer\PHPMailer\PHPMailer::class);
}
if (!$__pm_loaded) {
    $__src = __DIR__ . '/PHPMailer/src/';
    if (is_file($__src . 'PHPMailer.php')) {
        require_once $__src . 'Exception.php';
        require_once $__src . 'PHPMailer.php';
        require_once $__src . 'SMTP.php';
        $__pm_loaded = true;
    }
}
define('PHPMAILER_DISPONIBLE', $__pm_loaded);

/**
 * Envía un email HTML. Nunca lanza excepción: loguea y devuelve false si falla
 * o si PHPMailer no está, para no romper el flujo de la reserva.
 */
function enviarEmail(string $destinatario, string $asunto, string $html): bool
{
    if (!PHPMAILER_DISPONIBLE) {
        error_log('PHPMailer no está instalado. Email NO enviado a ' . $destinatario);
        return false;
    }
    if (MAIL_USER === '' || MAIL_PASS === '') {
        error_log('SMTP sin configurar (includes/secrets.php). Email NO enviado a ' . $destinatario);
        return false;
    }
    if (!filter_var($destinatario, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host       = MAIL_HOST;
        $mail->SMTPAuth   = true;
        $mail->Username   = MAIL_USER;
        $mail->Password   = MAIL_PASS;
        $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = MAIL_PORT;
        $mail->CharSet    = 'UTF-8';
        $mail->setFrom(MAIL_USER, MAIL_FROM_NAME);
        $mail->addAddress($destinatario);
        $mail->isHTML(true);
        $mail->Subject = $asunto;
        $mail->Body    = $html;
        $mail->AltBody = strip_tags(str_replace(['<br>', '</p>'], "\n", $html));
        $mail->send();
        return true;
    } catch (\Throwable $e) {
        error_log('Error al enviar email a ' . $destinatario . ': ' . $mail->ErrorInfo);
        return false;
    }
}

/* ---------------- Plantillas HTML ---------------- */

require_once __DIR__ . '/../templates/emails.php';

/* ---------------- Atajos por tipo de email ---------------- */

function enviarEmailConfirmacion(array $reserva): bool
{
    $m = emailConfirmacion($reserva);
    return enviarEmail((string) ($reserva['cliente_email'] ?? ''), $m['asunto'], $m['html']);
}

function enviarEmailCancelacionCliente(array $reserva): bool
{
    $m = emailCancelacionCliente($reserva);
    return enviarEmail((string) ($reserva['cliente_email'] ?? ''), $m['asunto'], $m['html']);
}

function enviarEmailCancelacionNegocio(array $reserva): bool
{
    $m = emailCancelacionNegocio($reserva);
    return enviarEmail((string) ($reserva['cliente_email'] ?? ''), $m['asunto'], $m['html']);
}
