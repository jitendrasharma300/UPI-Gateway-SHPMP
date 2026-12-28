<?php

namespace App\Support;

use App\Models\Order;

/**
 * Browser return URLs are merchant-controlled HTTPS destinations, not
 * server-side webhook destinations and not proof of payment.
 */
final class CheckoutReturnUrl
{
    public static function allowed(string $url, array $domains): bool
    {
        if (strlen($url) > 500 || preg_match('/[\x00-\x20\x7f]/', $url)
            || str_contains($url, '\\') || ! filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $parts = parse_url($url);
        if (! is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https'
            || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $host = strtolower($parts['host'] ?? '');
        if ($host === '') {
            return false;
        }

        foreach ($domains as $domain) {
            if (! is_string($domain) || trim($domain) === '') {
                continue;
            }
            $domain = strtolower(trim($domain));
            if ($host === $domain || str_ends_with($host, '.'.$domain)) {
                return true;
            }
        }
        return false;
    }

    public static function forOrder(Order $order): ?string
    {
        if (! in_array($order->status, [Order::PAID, Order::EXPIRED], true) || ! $order->redirect_url
            || ! $order->user?->isRedirectUrlAllowed($order->redirect_url)) {
            return null;
        }

        // Preserve the destination's own query and fragment, while inserting
        // a single server-generated value for each reserved parameter.
        [$base, $fragment] = array_pad(explode('#', $order->redirect_url, 2), 2, null);
        [$path, $query] = array_pad(explode('?', $base, 2), 2, '');
        $reserved = ['order_id', 'client_order_id', 'status'];
        $pairs = [];
        foreach (explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }
            $key = urldecode(explode('=', $pair, 2)[0]);
            $key = explode('[', str_replace(['.', ' '], '_', $key), 2)[0];
            if (! in_array($key, $reserved, true)) {
                $pairs[] = $pair;
            }
        }
        $pairs[] = http_build_query([
            'order_id' => $order->order_no,
            'client_order_id' => $order->client_order_id,
            'status' => $order->status,
        ], '', '&', PHP_QUERY_RFC3986);

        return $path.'?'.implode('&', $pairs).($fragment !== null ? '#'.$fragment : '');
    }
}
