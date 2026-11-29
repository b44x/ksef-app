<?php

namespace App\Webhooks;

/**
 * A webhook makes the server call an address somebody typed in: that address must be a public https one, never the
 * server's own network (localhost, 192.168.x.x, a cloud metadata address). Checked when it is saved and again before each call,
 * because a name can be pointed somewhere else later.
 */
final class UrlGuard
{
    public function __construct(private readonly Resolver $resolver) {}

    /** The reason the address is not allowed, or null when it is. */
    public function problem(string $url): ?string
    {
        $parts = parse_url($url);
        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || ! isset($parts['host'])) {
            return __('The address must start with https://.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return __('The address must not contain a login.');
        }
        $ips = $this->resolver->ips(trim($parts['host'], '[]'));
        if ($ips === []) {
            return __('The address could not be resolved.');
        }
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return __('The address points to a private or reserved network.');
            }
        }

        return null;
    }
}
