<?php
// C:\XOOCH\xooch\lib\routeros_api.class.php
class RouterosAPI
{
    public bool $debug = false;
    public bool $connected = false;
    public int $port = 8728;
    public int $timeout = 1;
    public int $attempts = 1;
    public int $delay = 0;
    public string $lastError = '';
    private $socket = null;

    public function connect(string $ip, string $login, string $password, int $port = 8728): bool
    {
        $this->port = $port;
        $this->lastError = '';

        for ($attempt = 1; $attempt <= $this->attempts; $attempt++) {
            $this->connected = false;
            $errno = 0;
            $errstr = '';
            $this->socket = @fsockopen($ip, $this->port, $errno, $errstr, $this->timeout);

            if ($this->socket) {
                socket_set_timeout($this->socket, $this->timeout);
                $this->write('/login', false);
                $this->write('=name=' . $login, false);
                $this->write('=password=' . $password);
                $response = $this->read(false);

                if (isset($response[0]) && $response[0] === '!done') {
                    $this->connected = true;
                    return true;
                }
                $this->lastError = $response[1] ?? 'Credenciales API rechazadas por RouterOS.';
                fclose($this->socket);
            } else {
                $this->lastError = "Sin conexión TCP a {$ip}:{$this->port} ({$errstr})";
            }
            if ($attempt < $this->attempts) {
                sleep($this->delay);
            }
        }
        return false;
    }

    public function disconnect(): void
    {
        if (is_resource($this->socket)) {
            fclose($this->socket);
        }
        $this->connected = false;
    }

    public function write(string $command, bool $param2 = true): bool
    {
        if (!$this->socket) {
            return false;
        }
        $data = explode("\n", $command);
        foreach ($data as $com) {
            $com = trim($com);
            if ($com === '') {
                continue;
            }
            fwrite($this->socket, $this->encodeLength(strlen($com)) . $com);
        }
        if ($param2) {
            fwrite($this->socket, chr(0));
        }
        return true;
    }

    public function read(bool $parse = true): array
    {
        $response = [];
        $receivedDone = false;

        while (true) {
            $byte = ord(fread($this->socket, 1));
            $length = 0;

            if ($byte & 128) {
                if (($byte & 192) === 128) {
                    $length = (($byte & 63) << 8) + ord(fread($this->socket, 1));
                } elseif (($byte & 224) === 192) {
                    $length = (($byte & 31) << 16) + (ord(fread($this->socket, 1)) << 8) + ord(fread($this->socket, 1));
                } elseif (($byte & 240) === 224) {
                    $length = (($byte & 15) << 24) + (ord(fread($this->socket, 1)) << 16) + (ord(fread($this->socket, 1)) << 8) + ord(fread($this->socket, 1));
                } else {
                    $length = (ord(fread($this->socket, 1)) << 24) + (ord(fread($this->socket, 1)) << 16) + (ord(fread($this->socket, 1)) << 8) + ord(fread($this->socket, 1));
                }
            } else {
                $length = $byte;
            }

            $_ = '';
            if ($length > 0) {
                $retlen = 0;
                while ($retlen < $length) {
                    $toread = $length - $retlen;
                    $chunk = fread($this->socket, $toread);
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    $_ .= $chunk;
                    $retlen = strlen($_);
                }
                $response[] = $_;
            }

            if ($_ === '!done') {
                $receivedDone = true;
            }

            $status = socket_get_status($this->socket);
            if ($length > 0) {
                if (!$this->connected && !$status['unread_bytes'] && !empty($response)) {
                    break;
                }
                if ($this->connected && !$status['unread_bytes'] && $receivedDone) {
                    break;
                }
            }
            if ($status['timed_out']) {
                break;
            }
        }

        return $parse ? $this->parseResponse($response) : $response;
    }

    public function parseResponse(array $response): array
    {
        $parsed = [];
        $current = null;
        foreach ($response as $x) {
            if (in_array($x, ['!fatal', '!re', '!trap'], true)) {
                if ($x === '!re') {
                    $current = &$parsed[];
                } else {
                    $current = &$parsed[$x][];
                }
            } elseif ($x !== '!done' && $current !== null) {
                $matches = [];
                if (preg_match('/^=([^=]+)=(.*)$/s', $x, $matches)) {
                    $current[$matches[1]] = $matches[2];
                }
            }
        }
        return $parsed;
    }

    public function comm(string $com, array $arr = []): array
    {
        $count = count($arr);
        $this->write($com, empty($arr));
        $i = 0;
        foreach ($arr as $k => $v) {
            $el = ($k[0] === '?') ? "$k=$v" : "=$k=$v";
            $last = ($i++ === $count - 1);
            $this->write($el, $last);
        }
        return $this->read();
    }

    private function encodeLength(int $length): string
    {
        if ($length < 0x80) {
            return chr($length);
        }
        if ($length < 0x4000) {
            $length |= 0x8000;
            return chr(($length >> 8) & 0xFF) . chr($length & 0xFF);
        }
        if ($length < 0x200000) {
            $length |= 0xC00000;
            return chr(($length >> 16) & 0xFF) . chr(($length >> 8) & 0xFF) . chr($length & 0xFF);
        }
        if ($length < 0x10000000) {
            $length |= 0xE0000000;
            return chr(($length >> 24) & 0xFF) . chr(($length >> 16) & 0xFF) . chr(($length >> 8) & 0xFF) . chr($length & 0xFF);
        }
        return chr(0xF0) . chr(($length >> 24) & 0xFF) . chr(($length >> 16) & 0xFF) . chr(($length >> 8) & 0xFF) . chr($length & 0xFF);
    }
}