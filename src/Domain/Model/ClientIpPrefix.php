<?php

declare(strict_types=1);

namespace Nowo\ShortLinkBundle\Domain\Model;

use function chr;
use function filter_var;
use function inet_ntop;
use function inet_pton;
use function is_string;
use function min;
use function ord;
use function str_repeat;
use function strlen;
use function substr;

use const FILTER_VALIDATE_IP;

/**
 * Truncated client network stored with a click (contract §3.1, §10): IPv4 `/24` and IPv6 `/48` by default, written as
 * `203.0.113.0/24` / `2001:db8:1234::/48`. The raw IP never leaves the request.
 */
final readonly class ClientIpPrefix
{
    /** Longest IPv6 prefix kept: a network, never an address. */
    public const MAX_IPV6_BITS = 64;

    private function __construct(public string $value)
    {
    }

    /**
     * Truncates a raw IP; null when the input is not an IP address. IPv4-mapped (`::ffff:0:0/96`) and 6to4
     * (`2002::/16`) addresses are treated as their embedded IPv4 address; Teredo (`2001:0::/32`) keeps only its
     * /32 prefix (the client part is the visitor's obfuscated IPv4).
     *
     * A longer IPv6 prefix than 64 bits is cut to 64: more bits can name one device, and an environment variable is not
     * held to the maximum of the configuration tree.
     *
     * @param int $ipv4Bits 16 to 32
     * @param int $ipv6Bits 32 to 64
     */
    public static function fromIp(?string $ip, int $ipv4Bits = 24, int $ipv6Bits = 48): ?self
    {
        if ($ip === null || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $binary = (string) inet_pton($ip);
        $bits   = min(self::MAX_IPV6_BITS, $ipv6Bits);
        if (strlen($binary) === 16 && substr($binary, 0, 12) === str_repeat("\0", 10) . "\xFF\xFF") {
            $binary = substr($binary, 12);
        } elseif (strlen($binary) === 16 && substr($binary, 0, 2) === "\x20\x02") {
            $binary = substr($binary, 2, 4);
        } elseif (strlen($binary) === 16 && substr($binary, 0, 4) === "\x20\x01\x00\x00") {
            $bits = 32;
        }
        $bits   = strlen($binary) === 4 ? $ipv4Bits : $bits;
        $masked = '';
        for ($i = 0; $i < strlen($binary); ++$i) {
            $keep = $bits - $i * 8;
            $mask = $keep >= 8 ? 0xFF : ($keep <= 0 ? 0 : (0xFF << (8 - $keep)) & 0xFF);
            $masked .= chr(ord($binary[$i]) & $mask);
        }
        $text = inet_ntop($masked);

        return is_string($text) ? new self($text . '/' . $bits) : null;
    }
}
