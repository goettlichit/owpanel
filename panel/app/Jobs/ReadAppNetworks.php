<?php

namespace App\Jobs;

use App\Servers\ScriptCall;

/**
 * Reads the Docker networks of an application server with their containers
 * (app-networks, E-239) in the query worker. Nothing is stored.
 */
class ReadAppNetworks extends ReadPanelBackups
{
    private const IPV4 = '/^(\d{1,3}\.){3}\d{1,3}$/';

    private const CIDR = '/^[0-9a-fA-F.:]{2,45}\/\d{1,3}$/';

    protected function call(): ScriptCall
    {
        return ScriptCall::appNetworks();
    }

    /**
     * Only what has the expected shape; the server is not trusted.
     *
     * @param  array<string, mixed>  $json
     * @return array<string, mixed>
     */
    protected function answer(array $json): array
    {
        $text = fn (mixed $value, int $max = 128): string => is_string($value) && strlen($value) <= $max && ! preg_match('/[\x00-\x1f\x7f]/', $value) ? $value : '';
        $address = fn (mixed $value): string => is_string($value) && (filter_var($value, FILTER_VALIDATE_IP) !== false) ? $value : '';
        $project = fn (mixed $value): string => is_string($value) && preg_match('/^[a-z][a-z0-9-]{0,30}[a-z0-9]$/', $value) ? $value : '';

        $networks = [];
        foreach (array_slice(is_array($json['networks'] ?? null) ? $json['networks'] : [], 0, 100) as $network) {
            if (! is_array($network) || $text($network['name'] ?? null) === '') {
                continue;
            }
            $subnets = [];
            foreach (array_slice(is_array($network['subnets'] ?? null) ? $network['subnets'] : [], 0, 10) as $subnet) {
                if (is_array($subnet) && is_string($subnet['subnet'] ?? null) && preg_match(self::CIDR, $subnet['subnet'])) {
                    $subnets[] = ['subnet' => $subnet['subnet'], 'gateway' => $address($subnet['gateway'] ?? null)];
                }
            }
            $containers = [];
            foreach (array_slice(is_array($network['containers'] ?? null) ? $network['containers'] : [], 0, 200) as $container) {
                if (! is_array($container)) {
                    continue;
                }
                $ports = array_values(array_filter(
                    array_slice(is_array($container['ports'] ?? null) ? $container['ports'] : [], 0, 50),
                    fn ($port) => is_string($port) && preg_match('/^[0-9a-fA-F.:\[\]]*:\d{0,5}->\d{1,5}\/(tcp|udp|sctp)$/', $port),
                ));
                $containers[] = [
                    'name' => $text($container['name'] ?? null),
                    'project' => $project($container['project'] ?? null),
                    'service' => $text($container['service'] ?? null, 64),
                    'ipv4' => is_string($container['ipv4'] ?? null) && preg_match(self::IPV4, $container['ipv4']) ? $container['ipv4'] : '',
                    'ipv6' => $address($container['ipv6'] ?? null),
                    'ports' => $ports,
                ];
            }
            $networks[] = [
                'name' => $text($network['name']),
                'driver' => $text($network['driver'] ?? null, 32),
                'scope' => $text($network['scope'] ?? null, 32),
                'internal' => ($network['internal'] ?? false) === true,
                'project' => $project($network['project'] ?? null),
                'subnets' => $subnets,
                'containers' => $containers,
            ];
        }

        return ['networks' => $networks];
    }
}
