<?php
// Servidor WebSocket nativo en PHP con soporte PTY (Sin Composer)
$host = '0.0.0.0';
$port = 8080;

$server = stream_socket_server("tcp://$host:$port", $errno, $errstr);
if (!$server) {
    die("Error al iniciar el servidor: $errstr ($errno)\n");
}

echo "Servidor WebSocket nativo escuchando en ws://$host:$port...\n";

while ($client = @stream_socket_accept($server, -1)) {
    // 1. Handshake inicial del protocolo WebSocket
    $request = fread($client, 2048);
    if (preg_match("/Sec-WebSocket-Key: (.*)\r\n/", $request, $matches)) {
        $key = trim($matches[1]);
        $accept = base64_encode(pack('H*', sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11')));
        $headers = "HTTP/1.1 101 Switching Protocols\r\n" .
                   "Upgrade: websocket\r\n" .
                   "Connection: Upgrade\r\n" .
                   "Sec-WebSocket-Accept: $accept\r\n\r\n";
        fwrite($client, $headers);
    } else {
        fclose($client);
        continue;
    }

    // 2. Abrir la Pseudo-Terminal (PTY) con /bin/bash
    $descriptors = array(
        0 => array("pty"), // stdin
        1 => array("pty"), // stdout
        2 => array("pty")  // stderr
    );

    $env = array_merge($_ENV, array('TERM' => 'xterm-256color'));
    $process = proc_open('/bin/bash', $descriptors, $pipes, null, $env);

    if (!is_resource($process)) {
        fclose($client);
        continue;
    }

    // Configurar streams no bloqueantes
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($client, false);

    // 3. Bucle de eventos bidireccional entre la PTY y el Cliente
    while (is_resource($process) && !feof($client)) {
        $read = array($pipes[1], $client);
        $write = null;
        $except = null;

        // Esperar actividad en las tuberías o en el socket
        if (stream_select($read, $write, $except, 0, 20000) > 0) {
            
            // Si la PTY produce salida -> Enviar al WebSocket
            if (in_array($pipes[1], $read)) {
                $data = fread($pipes[1], 8192);
                if ($data !== false && strlen($data) > 0) {
                    @fwrite($client, encodeWsFrame($data));
                }
            }

            // Si el cliente WebSocket envía datos -> Escribir en el stdin de la PTY
            if (in_array($client, $read)) {
                $raw = fread($client, 8192);
                if ($raw === false || strlen($raw) === 0) break; // Desconexión
                
                $decoded = decodeWsFrame($raw);
                if ($decoded['type'] === 'close') break;
                if ($decoded['payload'] !== '') {
                    fwrite($pipes[0], $decoded['payload']);
                }
            }
        }

        $status = proc_get_status($process);
        if (!$status['running']) break;
    }

    // Limpieza de recursos al desconectar
    fclose($pipes[0]);
    fclose($pipes[1]);
    proc_close($process);
    fclose($client);
}

// Codifica cadenas de texto plano en tramas compatibles con WebSocket
function encodeWsFrame($payload) {
    $length = strlen($payload);
    if ($length <= 125) {
        $header = pack('CC', 0x81, $length);
    } elseif ($length <= 65535) {
        $header = pack('CCn', 0x81, 126, $length);
    } else {
        $header = pack('CCNN', 0x81, 127, 0, $length);
    }
    return $header . $payload;
}

// Decodifica tramas con máscara enviadas por el navegador web
function decodeWsFrame($data) {
    if (strlen($data) < 2) return array('type' => 'text', 'payload' => '');
    $bytes = array_values(unpack('C*', $data));
    $opcode = $bytes[0] & 0x0F;
    if ($opcode === 0x8) return array('type' => 'close', 'payload' => '');

    $length = $bytes[1] & 0x7F;
    $maskOffset = 2;
    if ($length === 126) {
        $maskOffset = 4;
    } elseif ($length === 127) {
        $maskOffset = 10;
    }

    $masks = array_slice($bytes, $maskOffset, 4);
    $payloadData = array_slice($bytes, $maskOffset + 4);
    $unmasked = '';

    for ($i = 0; $i < count($payloadData); $i++) {
        $unmasked .= chr($payloadData[$i] ^ $masks[$i % 4]);
    }

    return array('type' => 'text', 'payload' => $unmasked);
}
