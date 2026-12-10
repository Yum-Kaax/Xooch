<?php
require_once __DIR__ . '/crypto_xooch.php';

class RamaRouterOSv7 {
    private $sock = null;
    public $lastError = '';
    public $timeout = 4;

    public function connect($ip, $user, $pass, $port = 8728) {
        if (function_exists('xooch_decrypt') && is_string($pass)) { $pass = xooch_decrypt($pass); }
        $this->disconnect();
        $this->lastError = '';

        $ip = trim((string)$ip);
        $user = trim((string)$user);
        if ($ip === '' || $user === '') {
            $this->lastError = 'No hay un router MikroTik configurado.';
            return false;
        }

        $errno = 0;
        $errstr = '';
        $sock = @stream_socket_client("tcp://{$ip}:{$port}", $errno, $errstr, $this->timeout);
        if (!$sock) {
            $this->lastError = "No se pudo conectar a {$ip}:{$port} ({$errstr})";
            return false;
        }

        stream_set_timeout($sock, $this->timeout);
        $this->sock = $sock;

        $res = $this->comm('/login', [
            'name'     => $user,
            'password' => $pass
        ]);

        if (isset($res['!fatal'])) {
            $this->lastError = (string)$res['!fatal'];
            $this->disconnect();
            return false;
        }

        if (isset($res['!trap'])) {
            $msg = $res['!trap'][0]['message'] ?? 'Usuario o contraseña API incorrectos.';
            $this->lastError = "RouterOS rechazó el acceso: {$msg}";
            $this->disconnect();
            return false;
        }

        if (!empty($res[0]['ret']) && strlen($res[0]['ret']) === 32) {
            $chal = @pack('H*', $res[0]['ret']);
            if ($chal !== false) {
                $md5 = '00' . md5("\x00" . $pass . $chal);
                $res2 = $this->comm('/login', [
                    'name'     => $user,
                    'response' => $md5
                ]);
                if (isset($res2['!trap']) || isset($res2['!fatal'])) {
                    $this->lastError = 'Falló autenticación MD5 en RouterOS.';
                    $this->disconnect();
                    return false;
                }
            }
        }

        return true;
    }

    public function comm($command, $params = []) {
        if (!$this->sock) {
            return ['!trap' => [['message' => 'Socket no conectado']]];
        }

        $words = [$command];
        foreach ($params as $k => $v) {
            if (is_int($k)) {
                $words[] = (string)$v;
            } elseif ($k === '.proplist' || $k[0] === '?' || $k[0] === '=') {
                $words[] = ($k[0] === '?' || $k[0] === '=') ? "{$k}={$v}" : "={$k}={$v}";
            } else {
                $words[] = "={$k}={$v}";
            }
        }

        if (!$this->writeSentence($words)) {
            return ['!trap' => [['message' => 'Error enviando comando a RouterOS']]];
        }

        return $this->readResponse();
    }

    public function disconnect() {
        if ($this->sock) {
            @fclose($this->sock);
            $this->sock = null;
        }
    }

    private function encodeLength($len) {
        if ($len < 0x80) {
            return chr($len);
        }
        if ($len < 0x4000) {
            $len |= 0x8000;
            return chr(($len >> 8) & 0xFF) . chr($len & 0xFF);
        }
        if ($len < 0x200000) {
            $len |= 0xC00000;
            return chr(($len >> 16) & 0xFF) . chr(($len >> 8) & 0xFF) . chr($len & 0xFF);
        }
        if ($len < 0x10000000) {
            $len |= 0xE0000000;
            return chr(($len >> 24) & 0xFF) . chr(($len >> 16) & 0xFF) . chr(($len >> 8) & 0xFF) . chr($len & 0xFF);
        }
        return chr(0xF0) . chr(($len >> 24) & 0xFF) . chr(($len >> 16) & 0xFF) . chr(($len >> 8) & 0xFF) . chr($len & 0xFF);
    }

    private function writeSentence($words) {
        $payload = '';
        foreach ($words as $w) {
            $payload .= $this->encodeLength(strlen($w)) . $w;
        }
        $payload .= "\x00";

        $total = strlen($payload);
        $sent = 0;
        while ($sent < $total) {
            $n = @fwrite($this->sock, substr($payload, $sent));
            if ($n === false || $n === 0) {
                return false;
            }
            $sent += $n;
        }
        return true;
    }

    private function readExact($bytes) {
        $buf = '';
        while (strlen($buf) < $bytes) {
            $chunk = @fread($this->sock, $bytes - strlen($buf));
            if ($chunk === false || $chunk === '') {
                $meta = @stream_get_meta_data($this->sock);
                if (!empty($meta['timed_out']) || feof($this->sock)) {
                    return false;
                }
                usleep(1000);
                continue;
            }
            $buf .= $chunk;
        }
        return $buf;
    }

    private function readWord() {
        $b1 = $this->readExact(1);
        if ($b1 === false) return false;
        $c = ord($b1);
        if ($c === 0) return '';

        if (($c & 0x80) === 0x00) {
            $len = $c;
        } elseif (($c & 0xC0) === 0x80) {
            $b2 = $this->readExact(1);
            if ($b2 === false) return false;
            $len = (($c & ~0xC0) << 8) + ord($b2);
        } elseif (($c & 0xE0) === 0xC0) {
            $b = $this->readExact(2);
            if ($b === false) return false;
            $len = (($c & ~0xE0) << 16) + (ord($b[0]) << 8) + ord($b[1]);
        } elseif (($c & 0xF0) === 0xE0) {
            $b = $this->readExact(3);
            if ($b === false) return false;
            $len = (($c & ~0xF0) << 24) + (ord($b[0]) << 16) + (ord($b[1]) << 8) + ord($b[2]);
        } elseif ($c === 0xF0) {
            $b = $this->readExact(4);
            if ($b === false) return false;
            $len = (ord($b[0]) << 24) + (ord($b[1]) << 16) + (ord($b[2]) << 8) + ord($b[3]);
        } else {
            return false;
        }

        if ($len === 0) return '';
        return $this->readExact($len);
    }

    private function readResponse() {
        $result = [];
        while (true) {
            $sentence = [];
            while (true) {
                $w = $this->readWord();
                if ($w === false) {
                    return $result;
                }
                if ($w === '') {
                    break;
                }
                $sentence[] = $w;
            }

            if (empty($sentence)) {
                continue;
            }

            $type = $sentence[0];
            $row = [];
            for ($i = 1; $i < count($sentence); $i++) {
                $item = $sentence[$i];
                if (isset($item[0]) && $item[0] === '=') {
                    $eq = strpos($item, '=', 1);
                    if ($eq !== false) {
                        $k = substr($item, 1, $eq - 1);
                        $v = substr($item, $eq + 1);
                        $row[$k] = $v;
                    }
                }
            }

            if ($type === '!re') {
                $result[] = $row;
            } elseif ($type === '!trap') {
                $result['!trap'][] = $row;
            } elseif ($type === '!fatal') {
                $result['!fatal'] = $sentence[1] ?? 'Error fatal en RouterOS';
                break;
            } elseif ($type === '!done') {
                if (!empty($row)) {
                    $result[] = $row;
                }
                break;
            }
        }
        return $result;
    }
}