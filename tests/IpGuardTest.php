<?php

namespace Restruct\Silverstripe\VideoConsentGate\Tests;

use Restruct\Silverstripe\VideoConsentGate\Net\IpGuard;
use SilverStripe\Dev\SapphireTest;

class IpGuardTest extends SapphireTest
{
    public function testPublicAddressesPass(): void
    {
        foreach (['93.184.215.14', '142.250.180.14', '2a00:1450:400e:80f::200e', '151.101.0.217'] as $ip) {
            $this->assertTrue(IpGuard::isPublic($ip), $ip);
        }
    }

    public function testNonPublicAddressesAreRejected(): void
    {
        $blocked = [
            # loopback, unspecified, "this network"
            '127.0.0.1', '127.8.9.10', '0.0.0.0', '0.1.2.3', '::1', '::',
            # private (RFC 1918) and carrier-grade NAT (RFC 6598)
            '10.1.2.3', '172.16.0.1', '172.31.255.255', '192.168.1.1', '100.64.0.1', '100.127.255.254',
            # link-local, including the cloud metadata address
            '169.254.169.254', 'fe80::1',
            # IPv6 unique local, multicast, IPv4-mapped/compatible private addresses
            'fd00::1', 'fc00::1', 'ff02::1', '::ffff:127.0.0.1', '::ffff:10.0.0.1', '::ffff:7f00:1',
            # reserved/benchmark/documentation/multicast/broadcast
            '198.18.0.1', '192.0.2.1', '198.51.100.1', '203.0.113.1', '224.0.0.1', '240.0.0.1', '255.255.255.255',
            '2001:db8::1', '64:ff9b::7f00:1',
            # not an address at all
            'localhost', '', 'i.ytimg.com', '1.2.3', '999.1.1.1',
        ];
        foreach ($blocked as $ip) {
            $this->assertFalse(IpGuard::isPublic($ip), $ip);
        }
    }

    public function testSpecialPurposeIpv6RangesAreRejected(): void
    {
        foreach ([
            # IPv4-translated (SIIT), local-use NAT64, benchmarking, ORCHID and ORCHIDv2, documentation, SRv6 SIDs
            '::ffff:0:a00:1', '::ffff:0:808:808', '64:ff9b:1::1', '64:ff9b:1:ffff::8.8.8.8', '2001:2::1', '2001:2:0:ffff::1',
            '2001:10::1', '2001:1f:ffff::1', '2001:20::1', '2001:2f:ffff::1', '3fff::1', '3fff:fff::1', '5f00::1',
            # well-known NAT64 and 6to4 carrying a private or loopback IPv4 address
            '64:ff9b::a00:1', '64:ff9b::7f00:1', '2002:a00:1::1', '2002:7f00:1::1', '2002:c0a8:101::1',
        ] as $ip) {
            $this->assertFalse(IpGuard::isPublic($ip), $ip);
        }
    }

    public function testEmbeddedPublicIpv4IsJudgedByThatAddress(): void
    {
        # NAT64 and 6to4 of a public address are as public as the address itself
        $this->assertTrue(IpGuard::isPublic('64:ff9b::808:808'));
        $this->assertTrue(IpGuard::isPublic('2002:808:808::1'));
        # Just outside the blocked ranges
        $this->assertTrue(IpGuard::isPublic('2001:30::1'));
        $this->assertTrue(IpGuard::isPublic('2001:4860:4860::8888'));
    }
}
