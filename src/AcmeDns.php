<?php
declare(strict_types=1);

/**
 * Een heel klein DNS-servertje voor Let's Encrypt via DNS (DNS-01), voor wie poort 80 niet vrij heeft (bv. een mailserver
 * op hetzelfde IP-adres) en geen API bij zijn DNS-provider. In de DNS staat één keer een delegatie:
 *     NS  _acme-challenge.<domein>  →  <naam van deze server>   (met een A-record naar het publieke IP)
 * Tijdens een aanvraag of vernieuwing start LetsEncrypt dit servertje (install/acme-dns.php); het geeft alleen op die
 * ene naam het TXT-record met de controlecode van Let's Encrypt, en stopt daarna weer. Op elke andere naam: REFUSED.
 * Het luistert op een hoge poort (standaard 8053, zonder root); de firewall van de server stuurt 53 daarheen.
 */
final class AcmeDns
{
    public const PORT = 8053;
    public const DIR = Installer::HELPER_DIR . '/acme-dns';
    private const T_A = 1;
    private const T_NS = 2;
    private const T_SOA = 6;
    private const T_TXT = 16;
    private const T_ANY = 255;

    public static function port(): int
    {
        $p = (int) (getenv('RZMON_DNS_PORT') ?: self::PORT);
        return $p > 1023 && $p < 65536 ? $p : self::PORT;
    }

    /** De naam waarop Let's Encrypt het TXT-record vraagt */
    public static function zone(string $domain): string
    {
        return '_acme-challenge.' . strtolower(rtrim($domain, '.'));
    }

    /** Het bestand met de controlecodes voor een domein (één per regel; de hook van certbot zet ze erin) */
    public static function tokenFile(string $domain): string
    {
        return self::DIR . '/' . preg_replace('/[^a-z0-9.-]/', '_', strtolower($domain)) . '.txt';
    }

    /** @return list<string> */
    public static function tokens(string $domain): array
    {
        $l = @file(self::tokenFile($domain), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        return array_values(array_filter(array_map('trim', $l), static fn($t) => (bool) preg_match('/^[A-Za-z0-9_-]{1,255}$/', $t)));
    }

    public static function addToken(string $domain, string $value): bool
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,255}$/', $value)) {
            return false;
        }
        @mkdir(self::DIR, 0750, true);
        $t = self::tokens($domain);
        $t[] = $value;
        return file_put_contents(self::tokenFile($domain), implode("\n", array_unique($t)) . "\n", LOCK_EX) !== false;
    }

    public static function removeToken(string $domain, ?string $value = null): void
    {
        $t = $value === null ? [] : array_values(array_diff(self::tokens($domain), [$value]));
        if ($t) {
            file_put_contents(self::tokenFile($domain), implode("\n", $t) . "\n", LOCK_EX);
        } else {
            @unlink(self::tokenFile($domain));
        }
    }

    // ------------------------------------------------------------------ DNS-berichten

    /**
     * Een vraag lezen. null = geen geldige vraag (dan geen antwoord).
     * @return array{id: int, opcode: int, rd: int, qname: string, qtype: int, question: string}|null
     */
    public static function parseQuery(string $pkt): ?array
    {
        if (strlen($pkt) < 17 || strlen($pkt) > 4096) {
            return null;
        }
        $h = unpack('nid/nflags/nqd/nan/nns/nar', substr($pkt, 0, 12));
        if (!$h || ($h['flags'] & 0x8000) || $h['qd'] !== 1) {
            return null;   // een antwoord, of niet precies één vraag
        }
        $pos = 12;
        $labels = [];
        while (true) {
            if ($pos >= strlen($pkt)) {
                return null;
            }
            $len = ord($pkt[$pos]);
            if ($len === 0) {
                $pos++;
                break;
            }
            if ($len > 63 || $pos + 1 + $len > strlen($pkt) || count($labels) > 127) {
                return null;   // ook geen compressie in de vraag
            }
            $labels[] = substr($pkt, $pos + 1, $len);
            $pos += 1 + $len;
        }
        if ($pos + 4 > strlen($pkt)) {
            return null;
        }
        $q = unpack('ntype/nclass', substr($pkt, $pos, 4));
        if (!$q) {
            return null;
        }
        return ['id' => $h['id'], 'opcode' => ($h['flags'] >> 11) & 0xF, 'rd' => ($h['flags'] >> 8) & 1,
            'qname' => strtolower(implode('.', $labels)), 'qtype' => $q['type'], 'question' => substr($pkt, 12, $pos + 4 - 12)];
    }

    /**
     * Het antwoord op een vraag: alleen voor de zone _acme-challenge.<domein> (TXT met de codes, SOA, NS); een naam
     * daaronder bestaat niet; elke andere naam wordt geweigerd.
     * @param array{id: int, opcode: int, rd: int, qname: string, qtype: int, question: string} $q
     * @param list<string> $txts
     */
    public static function respond(array $q, string $zone, string $ns, array $txts): string
    {
        $zone = strtolower(rtrim($zone, '.'));
        $rcode = 0;
        $an = [];
        $auth = [];
        $soa = self::rr(self::T_SOA, self::soaData($zone, $ns));
        if ($q['opcode'] !== 0) {
            $rcode = 4;   // NOTIMP
        } elseif ($q['qname'] === $zone) {
            if ($q['qtype'] === self::T_TXT || $q['qtype'] === self::T_ANY) {
                foreach ($txts as $t) {
                    $an[] = self::rr(self::T_TXT, chr(strlen($t)) . $t);
                }
            } elseif ($q['qtype'] === self::T_SOA) {
                $an[] = $soa;
            } elseif ($q['qtype'] === self::T_NS) {
                $an[] = self::rr(self::T_NS, self::name($ns));
            }
            if (!$an) {
                $auth[] = $soa;   // de naam bestaat, dit type niet (NODATA)
            }
        } elseif (str_ends_with($q['qname'], '.' . $zone)) {
            $rcode = 3;   // NXDOMAIN
            $auth[] = $soa;
        } else {
            $rcode = 5;   // REFUSED: wij zijn alleen voor deze ene naam
        }
        $flags = 0x8000 | ($q['opcode'] << 11) | ($rcode === 5 ? 0 : 0x0400) | ($q['rd'] << 8) | $rcode;
        return pack('nnnnnn', $q['id'], $flags, 1, count($an), count($auth), 0) . $q['question'] . implode('', $an) . implode('', $auth);
    }

    /** Een record voor de naam uit de vraag (compressie: 0xC00C), klasse IN, TTL 0 */
    private static function rr(int $type, string $data): string
    {
        return "\xC0\x0C" . pack('nnNn', $type, 1, 0, strlen($data)) . $data;
    }

    private static function name(string $n): string
    {
        $o = '';
        foreach (explode('.', strtolower(rtrim($n, '.'))) as $l) {
            if ($l !== '') {
                $o .= chr(strlen($l)) . substr($l, 0, 63);
            }
        }
        return $o . "\0";
    }

    private static function soaData(string $zone, string $ns): string
    {
        return self::name($ns) . self::name('hostmaster.' . $zone) . pack('NNNNN', (int) gmdate('ymdH') * 10, 3600, 600, 86400, 0);
    }

    /** Een vraag maken (voor de eigen controle) */
    public static function query(string $name, int $type, int $id): string
    {
        return pack('nnnnnn', $id & 0xFFFF, 0x0100, 1, 0, 0, 0) . self::name($name) . pack('nn', $type, 1);
    }

    /**
     * De TXT-records uit een antwoord (alleen het antwoorddeel; namen met compressie worden overgeslagen)
     * @return list<string>|null null = geen geldig antwoord
     */
    public static function parseTxt(string $pkt): ?array
    {
        if (strlen($pkt) < 12) {
            return null;
        }
        $h = unpack('nid/nflags/nqd/nan', substr($pkt, 0, 8));
        if (!$h || !($h['flags'] & 0x8000)) {
            return null;
        }
        $pos = 12;
        for ($i = 0; $i < $h['qd']; $i++) {
            $pos = self::skipName($pkt, $pos) + 4;
        }
        $out = [];
        for ($i = 0; $i < $h['an'] && $pos < strlen($pkt); $i++) {
            $pos = self::skipName($pkt, $pos);
            $r = unpack('ntype/nclass/Nttl/nlen', substr($pkt, $pos, 10));
            if (!$r) {
                return null;
            }
            $pos += 10;
            if ($r['type'] === self::T_TXT) {
                $d = substr($pkt, $pos, $r['len']);
                $s = '';
                for ($j = 0; $j < strlen($d); $j += 1 + ord($d[$j])) {
                    $s .= substr($d, $j + 1, ord($d[$j]));
                }
                $out[] = $s;
            }
            $pos += $r['len'];
        }
        return $out;
    }

    private static function skipName(string $pkt, int $pos): int
    {
        while ($pos < strlen($pkt)) {
            $l = ord($pkt[$pos]);
            if ($l === 0) {
                return $pos + 1;
            }
            if (($l & 0xC0) === 0xC0) {
                return $pos + 2;
            }
            $pos += 1 + $l;
        }
        return $pos;
    }

    // ------------------------------------------------------------------ het servertje zelf (install/acme-dns.php)

    /**
     * Luisteren op UDP en TCP tot $until (unix-tijd), of tot het stopbestand er is. Leest de codes bij elke vraag opnieuw.
     * @param callable(string): void $log
     */
    public static function serve(string $domain, string $ns, int $port, int $until, callable $log): int
    {
        $zone = self::zone($domain);
        $udp = @stream_socket_server("udp://0.0.0.0:$port", $e1, $s1, STREAM_SERVER_BIND);
        $tcp = @stream_socket_server("tcp://0.0.0.0:$port", $e2, $s2);
        if (!$udp || !$tcp) {
            $log("poort $port is niet te gebruiken: " . ($s1 ?: $s2));
            return 1;
        }
        $log("DNS voor $zone op poort $port (UDP en TCP)");
        $stop = self::DIR . '/stop';
        @unlink($stop);
        $n = 0;
        while (time() < $until && !is_file($stop)) {
            $r = [$udp, $tcp];
            $w = $x = null;
            if (@stream_select($r, $w, $x, 1) < 1) {
                continue;
            }
            foreach ($r as $s) {
                if ($s === $udp) {
                    $pkt = stream_socket_recvfrom($udp, 4096, 0, $peer);
                    $q = is_string($pkt) ? self::parseQuery($pkt) : null;
                    if ($q && $peer) {
                        stream_socket_sendto($udp, self::respond($q, $zone, $ns, self::tokens($domain)), 0, $peer);
                        $n++;
                        self::note($log, $q, (string) $peer, $zone);
                    }
                } else {
                    $c = @stream_socket_accept($tcp, 0, $peer);
                    if (!$c) {
                        continue;
                    }
                    stream_set_timeout($c, 3);
                    $len = fread($c, 2);
                    if (is_string($len) && strlen($len) === 2) {
                        $want = unpack('n', $len)[1] ?? 0;
                        $pkt = $want > 0 && $want <= 4096 ? (string) fread($c, $want) : '';
                        $q = self::parseQuery($pkt);
                        if ($q) {
                            $a = self::respond($q, $zone, $ns, self::tokens($domain));
                            fwrite($c, pack('n', strlen($a)) . $a);
                            $n++;
                            self::note($log, $q, (string) $peer, $zone);
                        }
                    }
                    fclose($c);
                }
            }
        }
        fclose($udp);
        fclose($tcp);
        @unlink($stop);
        $log("gestopt na $n vragen");
        return 0;
    }

    /**
     * @param callable(string): void $log
     * @param array{qname: string, qtype: int} $q
     */
    private static function note(callable $log, array $q, string $peer, string $zone): void
    {
        $t = [self::T_A => 'A', self::T_NS => 'NS', self::T_SOA => 'SOA', self::T_TXT => 'TXT', self::T_ANY => 'ANY'][$q['qtype']] ?? (string) $q['qtype'];
        if ($q['qname'] === $zone || str_ends_with($q['qname'], '.' . $zone)) {
            $log("vraag $t van " . preg_replace('/:\d+$/', '', $peer));
        }
    }

    /**
     * Zelf vragen (op de server zelf): antwoordt het servertje met deze code?
     * @return list<string>|null de TXT-records, null = geen antwoord
     */
    public static function ask(string $domain, int $port): ?array
    {
        $s = @stream_socket_client("udp://127.0.0.1:$port", $e, $m, 2);
        if (!$s) {
            return null;
        }
        stream_set_timeout($s, 2);
        $id = random_int(1, 65535);
        fwrite($s, self::query(self::zone($domain), self::T_TXT, $id));
        $a = fread($s, 4096);
        fclose($s);
        return is_string($a) && $a !== '' ? self::parseTxt($a) : null;
    }
}
