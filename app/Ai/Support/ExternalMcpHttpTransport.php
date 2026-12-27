<?php

namespace App\Ai\Support;

use GuzzleHttp\Handler\CurlHandler;
use Illuminate\Http\Client\PendingRequest;
use Laravel\Mcp\Client\Transport\HttpTransport;
use RuntimeException;

class ExternalMcpHttpTransport extends HttpTransport
{
    protected function request(array $headers = []): PendingRequest
    {
        $request = parent::request($headers);
        $url = parse_url($this->url());
        $host = trim($url['host'], '[]');
        $port = $url['port'] ?? ($url['scheme'] === 'https' ? 443 : 80);
        $literal = filter_var($host, FILTER_VALIDATE_IP);
        $records = $literal ? [] : (dns_get_record($host, DNS_A | DNS_AAAA) ?: []);
        $addresses = $literal ? [$host] : [...array_column($records, 'ip'), ...array_column($records, 'ipv6')];

        if ($addresses === []) {
            throw new RuntimeException('MCP endpoint could not be resolved.');
        }

        if (! config('external-mcp.allow_private_network')) {
            foreach ($addresses as $address) {
                if (! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
                    throw new RuntimeException('MCP endpoint is outside the permitted network.');
                }
            }
        }

        // Pin the checked DNS result and avoid environment proxies bypassing this check.
        $address = str_contains($addresses[0], ':') ? '['.$addresses[0].']' : $addresses[0];

        return $request->setHandler(new CurlHandler)->withOptions([
            'proxy' => '',
            'curl' => $literal ? [] : [CURLOPT_RESOLVE => [$host.':'.$port.':'.$address]],
        ]);
    }
}
