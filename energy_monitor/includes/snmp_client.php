<?php

/**
 * Minimal SNMPv2c GET. SNMPv3 is not opened here: it needs the net-snmp PHP extension.
 */

function snmp_ber_length(int $length): string
{
    if ($length < 128) {
        return chr($length);
    }
    $bytes = '';
    while ($length > 0) {
        $bytes = chr($length & 0xFF) . $bytes;
        $length >>= 8;
    }
    return chr(0x80 | strlen($bytes)) . $bytes;
}

function snmp_tlv(int $tag, string $value): string
{
    return chr($tag) . snmp_ber_length(strlen($value)) . $value;
}

function snmp_encode_int(int $number): string
{
    if ($number === 0) {
        return snmp_tlv(0x02, "\x00");
    }
    $negative = $number < 0;
    $value = $negative ? (~$number & 0x7FFFFFFF) + 1 : $number;
    $bytes = '';
    while ($value > 0) {
        $bytes = chr($value & 0xFF) . $bytes;
        $value >>= 8;
    }
    if ($bytes === '') {
        $bytes = "\x00";
    }
    if (!$negative && (ord($bytes[0]) & 0x80)) {
        $bytes = "\x00" . $bytes;
    }
    return snmp_tlv(0x02, $bytes);
}

function snmp_encode_oid(string $oid): string
{
    $parts = array_values(array_filter(explode('.', trim($oid)), 'strlen'));
    if (count($parts) < 2) {
        throw new InvalidArgumentException('OID is incomplete.');
    }
    $encoded = chr(((int) $parts[0]) * 40 + (int) $parts[1]);
    for ($i = 2, $n = count($parts); $i < $n; $i++) {
        $value = (int) $parts[$i];
        $chunk = chr($value & 0x7F);
        $value >>= 7;
        while ($value > 0) {
            $chunk = chr(0x80 | ($value & 0x7F)) . $chunk;
            $value >>= 7;
        }
        $encoded .= $chunk;
    }
    return snmp_tlv(0x06, $encoded);
}

function snmp_build_get(string $community, string $oid, int $requestId, int $version = 1): string
{
    $varbind = snmp_tlv(0x30, snmp_encode_oid($oid) . snmp_tlv(0x05, ''));
    $pdu = snmp_tlv(
        0xA0,
        snmp_encode_int($requestId)
        . snmp_encode_int(0)
        . snmp_encode_int(0)
        . snmp_tlv(0x30, $varbind)
    );
    return snmp_tlv(0x30, snmp_encode_int($version) . snmp_tlv(0x04, $community) . $pdu);
}

function snmp_read_length(string $packet, int &$offset): int
{
    $first = ord($packet[$offset]);
    $offset++;
    if ($first < 128) {
        return $first;
    }
    $count = $first & 0x7F;
    $length = 0;
    for ($i = 0; $i < $count; $i++) {
        $length = ($length << 8) | ord($packet[$offset]);
        $offset++;
    }
    return $length;
}

function snmp_read_tlv(string $packet, int &$offset): array
{
    $tag = ord($packet[$offset]);
    $offset++;
    $length = snmp_read_length($packet, $offset);
    $value = substr($packet, $offset, $length);
    $offset += $length;
    return [$tag, $value];
}

function snmp_decode_int(string $value): int
{
    $number = 0;
    $negative = (ord($value[0] ?? "\x00") & 0x80) !== 0;
    foreach (str_split($value) as $byte) {
        $number = ($number << 8) | ord($byte);
    }
    if ($negative) {
        $number -= 1 << (8 * strlen($value));
    }
    return $number;
}

function snmp_decode_oid(string $value): string
{
    if ($value === '') {
        return '';
    }
    $first = ord($value[0]);
    $parts = [intdiv($first, 40), $first % 40];
    $number = 0;
    for ($i = 1, $n = strlen($value); $i < $n; $i++) {
        $byte = ord($value[$i]);
        $number = ($number << 7) | ($byte & 0x7F);
        if (($byte & 0x80) === 0) {
            $parts[] = $number;
            $number = 0;
        }
    }
    return implode('.', $parts);
}

function snmp_decode_value(int $tag, string $value): string
{
    if ($tag === 0x02 || $tag === 0x41 || $tag === 0x42 || $tag === 0x43 || $tag === 0x46) {
        return (string) snmp_decode_int($value === '' ? "\x00" : $value);
    }
    if ($tag === 0x04) {
        return preg_match('/[^\x09\x0A\x0D\x20-\x7E]/', $value) ? strtoupper(bin2hex($value)) : $value;
    }
    if ($tag === 0x06) {
        return snmp_decode_oid($value);
    }
    if ($tag === 0x05) {
        return '';
    }
    if (in_array($tag, [0x80, 0x81, 0x82], true)) {
        return 'noSuchObject';
    }
    return strtoupper(bin2hex($value));
}

function snmp_response_value(string $packet): string
{
    $offset = 0;
    [, $message] = snmp_read_tlv($packet, $offset);
    $inner = 0;
    snmp_read_tlv($message, $inner);
    snmp_read_tlv($message, $inner);
    [, $pdu] = snmp_read_tlv($message, $inner);
    $pduOffset = 0;
    snmp_read_tlv($pdu, $pduOffset);
    [, $error] = snmp_read_tlv($pdu, $pduOffset);
    if (snmp_decode_int($error) !== 0) {
        throw new RuntimeException('SNMP error status ' . snmp_decode_int($error));
    }
    snmp_read_tlv($pdu, $pduOffset);
    [, $list] = snmp_read_tlv($pdu, $pduOffset);
    $listOffset = 0;
    [, $bind] = snmp_read_tlv($list, $listOffset);
    $bindOffset = 0;
    snmp_read_tlv($bind, $bindOffset);
    [$tag, $value] = snmp_read_tlv($bind, $bindOffset);
    $text = snmp_decode_value($tag, $value);
    if ($text === 'noSuchObject') {
        throw new RuntimeException('The agent has no value for that OID.');
    }
    return $text;
}

function snmp_v2c_get(string $host, int $port, string $community, string $oid, float $timeout = 2.0, int $version = 1): string
{
    if (!preg_match('/^(?:\d+\.)+\d+$/', $oid)) {
        throw new InvalidArgumentException('OID must be numeric.');
    }
    if (($version !== 0 && function_exists('snmp2_get')) || ($version === 0 && function_exists('snmpget'))) {
        try {
            return snmp_extension_get($host, $port, $community, $oid, $timeout, $version === 0);
        } catch (RuntimeException $e) {
            if (strpos($e->getMessage(), 'timed out') === false) {
                throw $e;
            }
            throw new RuntimeException('SNMP timed out after ' . $timeout . 's from ' . $host . ':' . $port . '. The transmitter did not answer. Re-enter the same read community used in the MIB browser, save, and test again. On the XAMPP PC run: php energy_monitor/snmp_probe.php ' . $host . ' COMMUNITY ' . ($version === 0 ? '1' : '2c') . '. If that command works and the page still times out, allow C:\\xampp\\apache\\bin\\httpd.exe through Windows Firewall for UDP.');
        }
    }
    $last = null;
    for ($attempt = 0; $attempt < 2; $attempt++) {
        $packet = snmp_build_get($community, $oid, random_int(1, 2147483647), $version);
        try {
            $response = function_exists('socket_create')
                ? snmp_udp_sockets($host, $port, $packet, $timeout)
                : snmp_udp_stream($host, $port, $packet, $timeout);
            return snmp_response_value($response);
        } catch (RuntimeException $e) {
            $last = $e;
            if (strpos($e->getMessage(), 'timed out') === false) {
                throw $e;
            }
        }
    }
    throw new RuntimeException('SNMP timed out after ' . $timeout . 's from ' . $host . ':' . $port . '. The transmitter did not answer. Re-enter the same read community used in the MIB browser, save, and test again. On the XAMPP PC run: php energy_monitor/snmp_probe.php ' . $host . ' COMMUNITY ' . ($version === 0 ? '1' : '2c') . '. If that command works and the page still times out, allow C:\\xampp\\apache\\bin\\httpd.exe through Windows Firewall for UDP.');
}

function snmp_extension_get(string $host, int $port, string $community, string $oid, float $timeout, bool $v1): string
{
    $previous = snmp_get_valueretrieval();
    snmp_set_valueretrieval(SNMP_VALUE_PLAIN);
    $target = $host . ':' . $port;
    $microseconds = (int) max(1, $timeout * 1000000);
    $value = $v1
        ? @snmpget($target, $community, $oid, $microseconds, 1)
        : @snmp2_get($target, $community, $oid, $microseconds, 1);
    snmp_set_valueretrieval($previous);
    if ($value === false) {
        throw new RuntimeException('SNMP timed out after ' . $timeout . 's.');
    }
    return (string) $value;
}

function snmp_udp_sockets(string $host, int $port, string $packet, float $timeout): string
{
    $socket = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
    if ($socket === false) {
        return snmp_udp_stream($host, $port, $packet, $timeout);
    }
    $usec = (int) ($timeout * 1000000);
    socket_set_option($socket, SOL_SOCKET, SO_RCVTIMEO, ['sec' => (int) $timeout, 'usec' => $usec % 1000000]);
    socket_set_option($socket, SOL_SOCKET, SO_SNDTIMEO, ['sec' => (int) $timeout, 'usec' => $usec % 1000000]);
    $sent = @socket_sendto($socket, $packet, strlen($packet), 0, $host, $port);
    if ($sent === false) {
        $error = socket_strerror(socket_last_error($socket));
        socket_close($socket);
        throw new RuntimeException('UDP send failed: ' . $error);
    }
    $response = '';
    $peer = '';
    $peerPort = 0;
    $received = @socket_recvfrom($socket, $response, 4096, 0, $peer, $peerPort);
    socket_close($socket);
    if ($received === false || $response === '') {
        throw new RuntimeException('SNMP timed out after ' . $timeout . 's.');
    }
    return $response;
}

function snmp_udp_stream(string $host, int $port, string $packet, float $timeout): string
{
    $errno = 0;
    $err = '';
    $socket = @stream_socket_client('udp://' . $host . ':' . $port, $errno, $err, $timeout);
    if (!$socket) {
        $detail = $err !== '' ? ': ' . $err : '';
        throw new RuntimeException('UDP could not be opened' . $detail . '. In XAMPP, uncomment extension=sockets in php.ini and restart Apache.');
    }
    $seconds = (int) $timeout;
    $micros = (int) (($timeout - $seconds) * 1000000);
    stream_set_blocking($socket, true);
    stream_set_timeout($socket, $seconds, $micros);
    $written = fwrite($socket, $packet);
    if ($written === false || $written < strlen($packet)) {
        fclose($socket);
        throw new RuntimeException('UDP send failed.');
    }
    $deadline = microtime(true) + $timeout;
    $response = '';
    while (microtime(true) < $deadline) {
        $read = [$socket];
        $write = null;
        $except = null;
        $remain = $deadline - microtime(true);
        $waitSec = (int) $remain;
        $waitUsec = (int) (($remain - $waitSec) * 1000000);
        $ready = @stream_select($read, $write, $except, $waitSec, max(0, $waitUsec));
        if ($ready === false || $ready === 0) {
            break;
        }
        $chunk = fread($socket, 4096);
        if (is_string($chunk) && $chunk !== '') {
            $response = $chunk;
            break;
        }
    }
    fclose($socket);
    if ($response === '') {
        throw new RuntimeException('SNMP timed out after ' . $timeout . 's.');
    }
    return $response;
}
