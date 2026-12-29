<?php

declare(strict_types=1);

/*
 * A network printer in a process of its own, started by FakePrinter: php printer.php <address> <behaviour>...
 * One behaviour per connection, the last one for all that follow. Writes its address, then one line of base64
 * per connection: what came out of the printer.
 */

const CUT = "\x1dVB\x03";

$server = stream_socket_server($argv[1], $errno, $error) ?: throw new RuntimeException($error);
echo stream_socket_get_name($server, false), "\n";

$behaviours = array_slice($argv, 2);
$open = [];
while ($connection = stream_socket_accept($server, -1)) {
    $behaviour = count($behaviours) > 1 ? array_shift($behaviours) : $behaviours[0];
    // otherwise PHP takes 8 KB from the network, whatever is asked for
    stream_set_read_buffer($connection, 0);
    $paper = '';
    $read = static function (int $length = 8192) use ($connection, &$paper): bool {
        $data = (string) @fread($connection, $length);
        $paper .= $data;

        return '' !== $data;
    };
    $readToTheCut = static function () use ($read, &$paper): void {
        while (!str_ends_with($paper, CUT) && $read()) {
        }
    };

    switch ($behaviour) {
        case 'healthy':
            while ($read()) {
            }
            break;
        case 'slow':
            while ($read(100)) {
                usleep(50_000);
            }
            break;
        case 'closes after the cut':
            $readToTheCut();
            break;
        case 'resets after the cut':
            // closing with a byte that nobody read sends a reset
            while (!str_ends_with((string) stream_socket_recvfrom($connection, 100_000, \STREAM_PEEK), CUT)) {
                usleep(1000);
            }
            $paper = (string) stream_socket_recvfrom($connection, 100_000, \STREAM_PEEK);
            break;
        case 'answers':
            while ($read(16)) {
                @fwrite($connection, "\x14\x00\x00\x0f");
            }
            break;
        case 'never closes':
            $readToTheCut();
            $open[] = $connection;
            break;
        case 'never sends':
            stream_socket_shutdown($connection, \STREAM_SHUT_WR);
            while ($read()) {
            }
            break;
        case 'breaks':
            $read(100);
            break;
        case 'breaks late':
            usleep(100_000);
            $read(100);
            break;
        case 'takes everything but the cut':
            // no reset: nothing is left unread when it closes
            usleep(100_000);
            $read(100_000);
            break;
        case 'hangs up at once':
            break;
        case 'stuck':
            $open[] = $connection;
            break;
        default:
            throw new InvalidArgumentException($behaviour);
    }
    'never closes' === $behaviour || 'stuck' === $behaviour || fclose($connection);
    unset($connection);
    echo base64_encode($paper), "\n";
}
