<?php

namespace App\Domain\Integrations\People;

use Closure;

/**
 * Protección SSRF para la URL de la API de personal que captura un usuario:
 * sólo http/https y, salvo `services.people.allow_private_network`, nunca
 * localhost, redes privadas, enlace local, CGNAT ni metadatos de la nube.
 *
 * Devuelve la IP ya validada para fijarla en la conexión (CURLOPT_RESOLVE) y
 * evitar que un DNS cambiante apunte después a una red interna.
 */
final class OutboundUrlGuard
{
    /** Rangos que `filter_var` no marca como privados o reservados. */
    private const EXTRA_BLOCKED = ['100.64.0.0/10', '192.0.0.0/24', '198.18.0.0/15'];

    /**
     * @param  (Closure(string): list<string>)|null  $resolver  host → IPs (sustituible en pruebas)
     */
    public function __construct(private readonly ?Closure $resolver = null) {}

    public static function allowsPrivateNetwork(): bool
    {
        return (bool) config('services.people.allow_private_network', false);
    }

    /**
     * @return array{host:string, port:int, ip:string}|null null si la red privada está permitida o el host ya es una IP
     *
     * @throws PeopleSourceException
     */
    public function check(string $url, bool $requireResolvable = true): ?array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = trim((string) ($parts['host'] ?? ''), '[]');
        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new PeopleSourceException('La URL debe empezar con http:// o https://.');
        }
        if (self::allowsPrivateNetwork()) {
            return null;
        }

        $literal = filter_var($host, FILTER_VALIDATE_IP) !== false;
        $ips = $literal ? [$host] : $this->resolve($host);
        if ($ips === []) {
            if ($requireResolvable) {
                throw new PeopleSourceException('No se pudo resolver la dirección de la API de personal.');
            }

            return null;
        }
        foreach ($ips as $ip) {
            if (! self::isPublic($ip)) {
                throw new PeopleSourceException('La API de personal no puede apuntar a una red interna (localhost, red privada o metadatos).');
            }
        }

        return $literal ? null : [
            'host' => $host,
            'port' => (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80)),
            'ip' => $ips[0],
        ];
    }

    public static function isPublic(string $ip): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }
        // IPv4 dentro de IPv6 (::ffff:a.b.c.d y NAT64 64:ff9b::a.b.c.d): se valida la IPv4.
        if (strlen($packed) === 16 && (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff") || str_starts_with($packed, "\x00\x64\xff\x9b".str_repeat("\0", 8)))) {
            return self::isPublic((string) inet_ntop(substr($packed, 12)));
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        foreach (self::EXTRA_BLOCKED as $cidr) {
            if (self::inRange($packed, $cidr)) {
                return false;
            }
        }

        return true;
    }

    private static function inRange(string $packed, string $cidr): bool
    {
        [$network, $bits] = explode('/', $cidr);
        $net = (string) inet_pton($network);
        if (strlen($net) !== strlen($packed)) {
            return false;
        }
        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);
        if (substr($packed, 0, $bytes) !== substr($net, 0, $bytes)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($packed[$bytes]) & $mask) === (ord($net[$bytes]) & $mask);
    }

    /**
     * @return list<string>
     */
    private function resolve(string $host): array
    {
        if ($this->resolver !== null) {
            return array_values(($this->resolver)($host));
        }

        $ips = @gethostbynamel($host) ?: [];
        $records = @dns_get_record($host, DNS_AAAA) ?: [];
        foreach ($records as $record) {
            if (isset($record['ipv6'])) {
                $ips[] = (string) $record['ipv6'];
            }
        }

        return array_values(array_unique($ips));
    }
}
