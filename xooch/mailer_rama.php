<?php
if (!function_exists('rama_smtp_escribir_todo')) {
    function rama_smtp_escribir_todo($sock, string $data): bool {
        $total   = strlen($data);
        $escrito = 0;
        while ($escrito < $total) {
            $chunk = substr($data, $escrito, 8192);
            $n = @fwrite($sock, $chunk);
            if ($n === false || $n === 0) {
                return false;
            }
            $escrito += $n;
        }
        return true;
    }

    function rama_smtp_leer_respuesta($sock): array {
        $codigo = 0;
        $texto  = '';
        while (!feof($sock)) {
            $linea = @fgets($sock, 515);
            if ($linea === false) {
                break;
            }
            $texto .= $linea;
            if (strlen($linea) >= 4 && is_numeric(substr($linea, 0, 3))) {
                $codigo = (int)substr($linea, 0, 3);
                if ($linea[3] === ' ') {
                    break;
                }
            }
        }
        return [$codigo, trim($texto)];
    }

    function rama_smtp_comando($sock, string $cmd, array $codigosEsperados): array {
        if (!rama_smtp_escribir_todo($sock, $cmd . "\r\n")) {
            return [false, "No se pudieron transmitir los datos al servidor SMTP (conexión interrumpida)."];
        }
        [$code, $resp] = rama_smtp_leer_respuesta($sock);
        if (!in_array($code, $codigosEsperados, true)) {
            return [false, "Error SMTP ({$code}): {$resp}"];
        }
        return [true, $resp];
    }

    function rama_enviar_correo_smtp(
        string $host,
        int $port,
        string $user,
        string $pass,
        string $fromName,
        string $toEmail,
        string $toName,
        string $subject,
        string $htmlBody,
        ?array $inlineImage = null,
        ?array $pdfAttachment = null
    ): array {
        if (!extension_loaded('openssl')) {
            return ['ok' => false, 'error' => 'La extensión OpenSSL no está activa en PHP.'];
        }

        $ctx = stream_context_create([
            'ssl' => [
                'verify_peer'       => false,
                'verify_peer_name'  => false,
                'allow_self_signed' => true
            ]
        ]);

        $proto = ($port === 465) ? 'ssl://' : 'tcp://';
        $sock = @stream_socket_client($proto . $host . ':' . $port, $errno, $errstr, 20, STREAM_CLIENT_CONNECT, $ctx);
        if (!$sock) {
            return ['ok' => false, 'error' => "No se pudo conectar a {$host}:{$port} ({$errstr}). Verifica tu conexión a internet."];
        }
        stream_set_timeout($sock, 30);

        [$code, $resp] = rama_smtp_leer_respuesta($sock);
        if ($code !== 220) {
            fclose($sock);
            return ['ok' => false, 'error' => "El servidor SMTP no respondió correctamente ({$resp})."];
        }

        [$ok, $msg] = rama_smtp_comando($sock, 'EHLO localhost', [250]);
        if (!$ok) {
            fclose($sock);
            return ['ok' => false, 'error' => $msg];
        }

        if ($port !== 465) {
            [$ok, $msg] = rama_smtp_comando($sock, 'STARTTLS', [220]);
            if (!$ok) {
                fclose($sock);
                return ['ok' => false, 'error' => 'El servidor no aceptó STARTTLS: ' . $msg];
            }

            $cryptoMethod = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
            if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
                $cryptoMethod |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
            }
            if (!@stream_socket_enable_crypto($sock, true, $cryptoMethod)) {
                fclose($sock);
                return ['ok' => false, 'error' => 'No se pudo iniciar el cifrado TLS con el servidor de correo.'];
            }

            [$ok, $msg] = rama_smtp_comando($sock, 'EHLO localhost', [250]);
            if (!$ok) {
                fclose($sock);
                return ['ok' => false, 'error' => $msg];
            }
        }

        [$ok, $msg] = rama_smtp_comando($sock, 'AUTH LOGIN', [334]);
        if (!$ok) {
            fclose($sock);
            return ['ok' => false, 'error' => $msg];
        }

        [$ok, $msg] = rama_smtp_comando($sock, base64_encode($user), [334]);
        if (!$ok) {
            fclose($sock);
            return ['ok' => false, 'error' => $msg];
        }

        [$ok, $msg] = rama_smtp_comando($sock, base64_encode($pass), [235]);
        if (!$ok) {
            fclose($sock);
            return ['ok' => false, 'error' => 'Gmail rechazó el correo o la contraseña. Usa una Contraseña de Aplicación de Google (16 letras) en el botón Correo SMTP.'];
        }

        [$ok, $msg] = rama_smtp_comando($sock, 'MAIL FROM:<' . $user . '>', [250]);
        if (!$ok) {
            fclose($sock);
            return ['ok' => false, 'error' => $msg];
        }

        [$ok, $msg] = rama_smtp_comando($sock, 'RCPT TO:<' . $toEmail . '>', [250, 251]);
        if (!$ok) {
            fclose($sock);
            return ['ok' => false, 'error' => 'Destinatario rechazado (' . $toEmail . '): ' . $msg];
        }

        [$ok, $msg] = rama_smtp_comando($sock, 'DATA', [354]);
        if (!$ok) {
            fclose($sock);
            return ['ok' => false, 'error' => $msg];
        }

        $safeFrom = '=?UTF-8?B?' . base64_encode($fromName) . '?=';
        $safeSubj = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        $toHeader = ($toName !== '')
            ? '=?UTF-8?B?' . base64_encode($toName) . '?= <' . $toEmail . '>'
            : '<' . $toEmail . '>';

        $hasInline = ($inlineImage !== null && !empty($inlineImage['path']) && file_exists($inlineImage['path']));
        $hasPdf    = ($pdfAttachment !== null && !empty($pdfAttachment['bytes']));

        if ($hasInline || $hasPdf) {
            $mixBoundary = 'RAMA_MIX_' . md5(uniqid((string)mt_rand(), true));
            $relBoundary = 'RAMA_REL_' . md5(uniqid((string)mt_rand(), true));

            $headers = [
                'Date: ' . date('r'),
                'From: ' . $safeFrom . ' <' . $user . '>',
                'To: ' . $toHeader,
                'Subject: ' . $safeSubj,
                'MIME-Version: 1.0',
                'Content-Type: multipart/mixed; boundary="' . $mixBoundary . '"'
            ];

            $bodyMime = "--{$mixBoundary}\r\n";

            if ($hasInline) {
                $cid    = $inlineImage['cid'] ?? 'logo_nodo';
                $mime   = $inlineImage['mime'] ?? 'image/png';
                $fname  = $inlineImage['name'] ?? 'logo_nodo.png';
                $imgB64 = chunk_split(base64_encode((string)file_get_contents($inlineImage['path'])), 76, "\r\n");

                $bodyMime .= "Content-Type: multipart/related; boundary=\"{$relBoundary}\"\r\n\r\n";
                $bodyMime .= "--{$relBoundary}\r\n";
                $bodyMime .= "Content-Type: text/html; charset=UTF-8\r\n";
                $bodyMime .= "Content-Transfer-Encoding: base64\r\n\r\n";
                $bodyMime .= chunk_split(base64_encode($htmlBody), 76, "\r\n") . "\r\n";
                $bodyMime .= "--{$relBoundary}\r\n";
                $bodyMime .= "Content-Type: {$mime}; name=\"{$fname}\"\r\n";
                $bodyMime .= "Content-Transfer-Encoding: base64\r\n";
                $bodyMime .= "Content-ID: <{$cid}>\r\n";
                $bodyMime .= "Content-Disposition: inline; filename=\"{$fname}\"\r\n\r\n";
                $bodyMime .= $imgB64 . "\r\n";
                $bodyMime .= "--{$relBoundary}--\r\n";
            } else {
                $bodyMime .= "Content-Type: text/html; charset=UTF-8\r\n";
                $bodyMime .= "Content-Transfer-Encoding: base64\r\n\r\n";
                $bodyMime .= chunk_split(base64_encode($htmlBody), 76, "\r\n") . "\r\n";
            }

            if ($hasPdf) {
                $pdfName = $pdfAttachment['filename'] ?? 'Comprobante_Detallado.pdf';
                $pdfB64  = chunk_split(base64_encode((string)$pdfAttachment['bytes']), 76, "\r\n");
                $bodyMime .= "--{$mixBoundary}\r\n";
                $bodyMime .= "Content-Type: application/pdf; name=\"{$pdfName}\"\r\n";
                $bodyMime .= "Content-Transfer-Encoding: base64\r\n";
                $bodyMime .= "Content-Disposition: attachment; filename=\"{$pdfName}\"\r\n\r\n";
                $bodyMime .= $pdfB64 . "\r\n";
            }

            $bodyMime .= "--{$mixBoundary}--";
            $mensajeRaw = implode("\r\n", $headers) . "\r\n\r\n" . $bodyMime . "\r\n.";
        } else {
            $headers = [
                'Date: ' . date('r'),
                'From: ' . $safeFrom . ' <' . $user . '>',
                'To: ' . $toHeader,
                'Subject: ' . $safeSubj,
                'MIME-Version: 1.0',
                'Content-Type: text/html; charset=UTF-8',
                'Content-Transfer-Encoding: base64'
            ];
            $mensajeRaw = implode("\r\n", $headers) . "\r\n\r\n" . chunk_split(base64_encode($htmlBody), 76, "\r\n") . ".";
        }

        [$ok, $msg] = rama_smtp_comando($sock, $mensajeRaw, [250]);
        if (!$ok) {
            fclose($sock);
            return ['ok' => false, 'error' => $msg];
        }

        @rama_smtp_escribir_todo($sock, "QUIT\r\n");
        fclose($sock);
        return ['ok' => true, 'error' => ''];
    }
}