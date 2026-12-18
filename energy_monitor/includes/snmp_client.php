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
    if (!function_exists('socket_create')) {
        throw new RuntimeException('The PHP sockets extension is required for SNMP.');
    }
    $socket = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
    if ($socket === false) {
        throw new RuntimeException('UDP socket could not be opened.');
    }
    $usec = (int) ($timeout * 1000000);
    socket_set_option($socket, SOL_SOCKET, SO_RCVTIMEO, ['sec' => (int) $timeout, 'usec' => $usec % 1000000]);
    socket_set_option($socket, SOL_SOCKET, SO_SNDTIMEO, ['sec' => (int) $timeout, 'usec' => $usec % 1000000]);
    $packet = snmp_build_get($community, $oid, random_int(1, 2147483647), $version);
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
    return snmp_response_value($response);
}
