<?php

declare(strict_types=1);

namespace Servicio;

/**
 * Envío de correo mínimo, sin dependencias nuevas: usa la función nativa
 * mail() de PHP en vez de una librería (PHPMailer, Symfony Mailer...),
 * que el proyecto no tiene instalada — ver docblock de
 * PasswordResetService para el resto del razonamiento de este sprint.
 *
 * mail() en Windows (este entorno XAMPP) NO necesita sendmail: lee las
 * directivas `SMTP` / `smtp_port` / `sendmail_from` de php.ini y se
 * conecta directamente a ese relevo SMTP. Hoy esas directivas apuntan al
 * valor por defecto de XAMPP (SMTP=localhost, smtp_port=25), que no
 * tiene ningún servidor real escuchando — por lo tanto mail() devolverá
 * false (o tardará en fallar la conexión) hasta que un administrador
 * configure un relevo SMTP real en php.ini, o se cambie esta clase por
 * una que hable SMTP con autenticación. No se inventa aquí ningún envío
 * simulado ni se escribe el correo en un archivo/log accesible
 * públicamente: si el envío falla, se registra solo en el log técnico
 * interno (storage/logs) y el llamador decide qué mostrar al usuario
 * (nunca revelando si el correo existe).
 */
class MailService
{
    public function enviar(string $destinatario, string $asunto, string $cuerpoTexto): bool
    {
        $fromAddress = (string) config('mail.from_address');
        $fromName = (string) config('mail.from_name');

        $cabeceras = sprintf(
            "From: %s <%s>\r\nContent-Type: text/plain; charset=UTF-8",
            $fromName,
            $fromAddress
        );

        $enviado = @mail($destinatario, $asunto, $cuerpoTexto, $cabeceras);

        if (!$enviado) {
            error_log(
                sprintf(
                    "[%s] MailService: no fue posible enviar correo a un destinatario (revisar configuración SMTP en php.ini).\n",
                    date('Y-m-d H:i:s')
                ),
                3,
                storage_path('logs/app.log')
            );
        }

        return $enviado;
    }
}
