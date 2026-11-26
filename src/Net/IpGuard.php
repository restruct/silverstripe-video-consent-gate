<?php

namespace Restruct\Silverstripe\VideoConsentGate\Net;

/**
 * Decides whether an IP address is a public, globally routable unicast address: the only kind the poster
 * fetcher may connect to. Everything else (loopback, private, link-local incl. cloud metadata, CGNAT, unique
 * local, multicast, reserved, documentation ranges, and IPv6 forms that embed one of those IPv4 addresses) is
 * refused, so a DNS answer pointing at the internal network cannot turn the endpoint into an SSRF proxy.
 */
class IpGuard
{
    /**
     * IPv4 ranges refused on top of PHP's FILTER_FLAG_NO_PRIV_RANGE / NO_RES_RANGE, whose lists differ between
     * PHP versions; listing them here keeps the result the same on 8.1 to 8.4.
     */
    private const BLOCKED_V4 = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24',
        '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4', '255.255.255.255/32',
    ];

    /**
     * IPv6 ranges refused outright. Ranges that embed an IPv4 address (mapped, compatible, well-known NAT64,
     * 6to4) are not listed here: their IPv4 part is checked instead, see embeddedIpv4(). Checked before that
     * extraction, so a blocked range wins over an embedded public address.
     */
    private const BLOCKED_V6 = [
        '::/128', '::1/128',
        # IPv4-translated (SIIT, RFC 7915): not routable to the public internet as such
        '::ffff:0:0:0/96',
        # local-use NAT64 (RFC 8215), discard-only (RFC 6666)
        '64:ff9b:1::/48', '100::/64',
        # Teredo, benchmarking, ORCHID, ORCHIDv2, documentation (2001:db8::/32 and 3fff::/20)
        '2001::/32', '2001:2::/48', '2001:10::/28', '2001:20::/28', '2001:db8::/32', '3fff::/20',
        # SRv6 SIDs (RFC 9602), unique local, link-local, site-local (deprecated), multicast
        '5f00::/16', 'fc00::/7', 'fe80::/10', 'fec0::/10', 'ff00::/8',
    ];

    public static function isPublic(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return !self::inAnyRange($ip, self::BLOCKED_V4)
                && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }

        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return false;
        }

        if (self::inAnyRange($ip, self::BLOCKED_V6)) {
            return false;
        }
        $v4 = self::embeddedIpv4($ip);
        if ($v4 !== null) {
            return self::isPublic($v4);
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /**
     * The IPv4 address carried inside an IPv4-mapped (::ffff:0:0/96), IPv4-compatible (::/96), NAT64
     * (64:ff9b::/96) or 6to4 (2002::/16) IPv6 address; null for any other IPv6 address.
     */
    private static function embeddedIpv4(string $ip): ?string
    {
        $bin = inet_pton($ip);
        if ($bin === false || strlen($bin) !== 16) {
            return null;
        }
        $prefix96 = substr($bin, 0, 12);
        if ($prefix96 === str_repeat("\0", 10) . "\xff\xff"
            || $prefix96 === hex2bin('0064ff9b0000000000000000')
            # ::/96 compatible, but not :: and ::1 themselves (those are refused as their own ranges)
            || ($prefix96 === str_repeat("\0", 12) && substr($bin, 12, 3) !== "\0\0\0")
        ) {
            return inet_ntop(substr($bin, 12, 4)) ?: null;
        }
        if (substr($bin, 0, 2) === "\x20\x02") {
            return inet_ntop(substr($bin, 2, 4)) ?: null;
        }

        return null;
    }

    /**
     * @param string[] $cidrs
     */
    private static function inAnyRange(string $ip, array $cidrs): bool
    {
        $bin = inet_pton($ip);
        foreach ($cidrs as $cidr) {
            [$net, $bits] = explode('/', $cidr);
            $netBin = inet_pton($net);
            if ($netBin === false || strlen($netBin) !== strlen($bin)) {
                continue;
            }
            $bits = (int) $bits;
            $bytes = intdiv($bits, 8);
            if (substr($bin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
                continue;
            }
            $rest = $bits % 8;
            if ($rest === 0) {
                return true;
            }
            $mask = (0xff << (8 - $rest)) & 0xff;
            if ((ord($bin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask)) {
                return true;
            }
        }

        return false;
    }
}
