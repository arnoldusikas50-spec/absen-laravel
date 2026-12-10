<?php

namespace App\Libraries;

/**
 * kode ini murni socket PHP tanpa pemanggilan framework, belum diuji
 * terhadap perangkat MikroTik di sini).
 * Based on standard routeros-api
 */
class RouterosAPI
{
    public bool $debug = false;

    public bool $connected = false;

    public int $port = 8728;

    public bool $ssl = false;

    public int $timeout = 3;

    public int $attempts = 3;

    public int $delay = 3;

    /** @var resource|false|null */
    public mixed $socket = null;

    public ?int $error_no = null;

    public ?string $error_str = null;

    private static function strVal(mixed $v): string
    {
        return is_scalar($v) ? (string) $v : '';
    }

    public function debug(string $text): void
    {
        if ($this->debug) {
            echo $text."\n";
        }
    }

    public function connect(string $ip, string $login, string $password, int $port = 8728): bool
    {
        $this->port = $port;
        for ($i = 1; $i <= $this->attempts; $i++) {
            $this->connected = $this->attempt_connect($ip, $login, $password);
            if (! $this->connected) {
                sleep($this->delay);
            } else {
                return true;
            }
        }

        return false;
    }

    public function attempt_connect(string $ip, string $login, string $password): bool
    {
        $protocol = ($this->ssl) ? 'ssl://' : '';
        $context = stream_context_create(['ssl' => ['ciphers' => 'ADH:ALL', 'verify_peer' => false, 'verify_peer_name' => false]]);
        $this->socket = @stream_socket_client($protocol.$ip.':'.$this->port, $this->error_no, $this->error_str, $this->timeout, STREAM_CLIENT_CONNECT, $context);

        if ($this->socket) {
            stream_set_timeout($this->socket, $this->timeout);
            $this->write('/login', false);
            $this->write('=name='.$login, false);
            $this->write('=password='.$password);
            $response = $this->read(false);

            if (isset($response[0][0]) && $response[0][0] === '!done') {
                return true;
            }
        }

        return false;
    }

    public function disconnect(): void
    {
        if ($this->socket) {
            fclose($this->socket);
        }
        $this->connected = false;
    }

    /** @return list<array<string, string>> */
    public function parse_response(mixed $response): array
    {
        if (is_array($response)) {
            $parsed = [];
            foreach ($response as $x) {
                if (! is_array($x)) {
                    continue;
                }
                if (in_array('!re', $x, true)) {
                    $p = [];
                    foreach ($x as $k => $v) {
                        if ($k !== 0) {
                            $pair = explode('=', self::strVal($v), 2);
                            if (isset($pair[1])) {
                                $p[$pair[0]] = $pair[1];
                            }
                        }
                    }
                    $parsed[] = $p;
                }
            }

            return $parsed;
        }

        return [];
    }

    /**
     * @param  array<string|int, mixed>  $arr
     * @return array<mixed>|false
     */
    public function comm(string $comm, array $arr = []): array|false
    {
        if (! $this->connected) {
            return false;
        }
        $count = count($arr);
        $this->write($comm, ! ($count > 0));
        $i = 0;
        foreach ($arr as $k => $v) {
            switch ($k) {
                case '-':
                    $this->write('='.self::strVal($v), ($i + 1 == $count));
                    break;
                default:
                    $this->write('='.self::strVal($k).'='.self::strVal($v), ($i + 1 == $count));
            }
            $i++;
        }

        return $this->read();
    }

    /** @return list<array<array-key, string>> */
    public function read(bool $parse = true): array
    {
        $response = [];
        if ($this->socket) {
            while (true) {
                $length = $this->decode_length();
                if ($length === false) {
                    // Check if socket is still alive or needed handling
                    break;
                }

                $line = stream_get_contents($this->socket, $length) ?: '';

                if (trim($line) == '!done') {
                    $response[] = explode("\n", '!done');
                    break;
                } elseif (trim($line) == '!trap') {
                    // Error trap, read next line for message usually
                    // Simple implementation:
                    $response[] = explode("\n", '!trap');
                } elseif (trim($line) == '!re') {
                    $response[] = [];
                } elseif (str_starts_with($line, '=')) {
                    $parts = explode('=', substr($line, 1), 2);
                    if (isset($parts[1])) {
                        $last = count($response) - 1;
                        if ($last < 0) {
                            $response[] = [];
                            $last = 0;
                        }
                        $response[$last][$parts[0]] = $parts[1];
                    }
                }

                // Simpler approach compatible with many versions:
                // Just use the standard loop logic often found in API class version 1.6
            }
            // Retrying the standard known-good read loop logic for stability:
        }

        return $response;
    }

    // Using a more robust read/write implementation embedded below for reliability
    public string $buffer = '';

    public function write(string $command, bool $param2 = true): void
    {
        if ($command) {
            $data = $command;
            $this->send_packet($data);
        }
        if ($param2) {
            $this->send_packet('');
        }
    }

    private function encode_length(int $length): string
    {
        if ($length < 0x80) {
            $length = chr($length);
        } elseif ($length < 0x4000) {
            $length = chr(($length >> 8) | 0x80).chr($length & 0xFF);
        } elseif ($length < 0x200000) {
            $length = chr(($length >> 16) | 0xC0).chr(($length >> 8) & 0xFF).chr($length & 0xFF);
        } elseif ($length < 0x10000000) {
            $length = chr(($length >> 24) | 0xE0).chr(($length >> 16) & 0xFF).chr(($length >> 8) & 0xFF).chr($length & 0xFF);
        } else {
            $length = chr(0xF0).chr(($length >> 24) & 0xFF).chr(($length >> 16) & 0xFF).chr(($length >> 8) & 0xFF).chr($length & 0xFF);
        }

        return $length;
    }

    private function send_packet(string $data): void
    {
        if (! is_resource($this->socket)) {
            return;
        }
        $len = $this->encode_length(strlen($data));
        fwrite($this->socket, $len.$data);
        // $this->debug('>>> ' . $data);
    }

    private function decode_length(): int|false
    {
        if (! is_resource($this->socket)) {
            return false;
        }
        $byte = @fread($this->socket, 1);
        if ($byte === false || $byte === '') {
            return false;
        }
        $length = ord($byte);
        if (($length & 0x80) == 0x00) {
            return $length;
        } elseif (($length & 0xC0) == 0x80) {
            $length = (($length & 0x3F) << 8) | ord(fread($this->socket, 1) ?: "\0");
        } elseif (($length & 0xE0) == 0xC0) {
            $length = (($length & 0x1F) << 16) | ord(fread($this->socket, 1) ?: "\0") << 8 | ord(fread($this->socket, 1) ?: "\0");
        } elseif (($length & 0xF0) == 0xE0) {
            $length = (($length & 0x0F) << 24) | ord(fread($this->socket, 1) ?: "\0") << 16 | ord(fread($this->socket, 1) ?: "\0") << 8 | ord(fread($this->socket, 1) ?: "\0");
        } else {
            $length = ord(fread($this->socket, 1) ?: "\0") << 24 | ord(fread($this->socket, 1) ?: "\0") << 16 | ord(fread($this->socket, 1) ?: "\0") << 8 | ord(fread($this->socket, 1) ?: "\0");
        }

        return $length;
    }

    // Override Read for robustness
    /** @return array<array-key, mixed> */
    public function read_v2(bool $parse = true): array
    {
        $RESPONSE = [];
        $received_done = false;
        while (is_resource($this->socket)) {
            // Read first byte of length
            $byte = @fread($this->socket, 1);
            if ($byte === false || $byte === '') { // Connection closed?
                break;
            }

            // Decode length
            $length = ord($byte);
            if (($length & 0x80) == 0x00) {
                // $length = $length;
            } elseif (($length & 0xC0) == 0x80) {
                $length = (($length & 0x3F) << 8) | ord(fread($this->socket, 1) ?: "\0");
            } elseif (($length & 0xE0) == 0xC0) {
                $length = (($length & 0x1F) << 16) | ord(fread($this->socket, 1) ?: "\0") << 8 | ord(fread($this->socket, 1) ?: "\0");
            } elseif (($length & 0xF0) == 0xE0) {
                $length = (($length & 0x0F) << 24) | ord(fread($this->socket, 1) ?: "\0") << 16 | ord(fread($this->socket, 1) ?: "\0") << 8 | ord(fread($this->socket, 1) ?: "\0");
            } else {
                $length = ord(fread($this->socket, 1) ?: "\0") << 24 | ord(fread($this->socket, 1) ?: "\0") << 16 | ord(fread($this->socket, 1) ?: "\0") << 8 | ord(fread($this->socket, 1) ?: "\0");
            }

            $line = '';
            if ($length > 0) {
                $line = '';
                while (strlen($line) < $length) {
                    $chunk = fread($this->socket, max(1, $length - strlen($line)));
                    if ($chunk === false) {
                        break 2;
                    }
                    $line .= $chunk;
                }
            }

            // $this->debug('<<< ' . $line);

            if ($line == '!done') {
                $received_done = true;
                break;
            } elseif ($line == '!trap') {
                // Trap
            } elseif ($line == '!re') {
                $RESPONSE[] = []; // New Row
            } else {
                // Attribute
                if (substr($line, 0, 1) == '=') {
                    $matches = explode('=', substr($line, 1), 2);
                    if (isset($matches[1])) {
                        // Add to last row
                        $last_idx = count($RESPONSE) - 1;
                        if ($last_idx < 0) {
                            // Unexpected attribute before !re, maybe login response
                            $RESPONSE['attr'][] = $matches;
                        } else {
                            $RESPONSE[$last_idx][$matches[0]] = $matches[1];
                        }
                    }
                }
            }
        }

        return $RESPONSE;
    }
}
