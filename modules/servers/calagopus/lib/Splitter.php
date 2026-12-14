<?php

namespace WHMCS\Module\Server\Calagopus;

/**
 * An error whose message is written by this module and is safe to show to a client.
 */
class SplitterException extends \Exception
{
}

/**
 * Server splitter: lets the owner of a service divide the plan's memory and disk between
 * the primary server (external_id = "<service id>") and split servers
 * (external_id = "<service id>sub<N>").
 *
 * Rules this class is built around:
 *  - Nothing the browser sends is ever placed in a URL. A server id from the browser is only
 *    compared against the list this class loaded from the panel itself; the UUID used in an
 *    API call always comes from that list.
 *  - The egg is an allow-list: a submitted egg must be one of the eggs this class fetched.
 *  - No panel response is passed on. Only named, typed fields leave this class, and panel
 *    error text never reaches the client.
 *  - The whole request is validated before the first change is made, and changes run in an
 *    order (shrink, delete, grow, create) that never exceeds the plan, even if a step fails.
 */
class Splitter
{
    public const UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
    public const NAME_PATTERN = '/\A[\p{L}\p{N}][\p{L}\p{M}\p{N} ._\-+#()\[\]!:,\'&@]{2,63}\z/u';
    public const NAME_HELP = 'Use 3 to 64 characters: letters, numbers, spaces and . _ - + # ( ) [ ] ! : , \' & @';

    /** Largest memory or disk value (MB) accepted for one server. */
    public const MAX_MB = 16777216;

    private const MAX_ROWS = 64;
    private const CATALOG_TTL = 300;

    /** @var callable|null fn(string $action, mixed $request, mixed $response): void */
    public static $logger = null;

    /** @var callable|null fn(string $key): ?string */
    public static $cacheGet = null;

    /** @var callable|null fn(string $key, string $value, int $ttl): void */
    public static $cacheSet = null;

    // ─── Settings ─────────────────────────────────────────────────────────────

    /**
     * Read the splitter options from the server's Access Hash field ("key=value" per line).
     * Every value is range-checked; anything malformed falls back to its default.
     */
    public static function settings(string $accessHash): array
    {
        $raw = [];
        foreach (preg_split('/\R/', $accessHash) ?: [] as $line) {
            if (strpos($line, '=') !== false) {
                [$key, $value] = explode('=', $line, 2);
                $raw[strtolower(trim($key))] = trim($value);
            }
        }

        $int = static function (string $key, int $default, int $min, int $max) use ($raw): int {
            $value = $raw[$key] ?? '';

            return preg_match('/\A[0-9]{1,9}\z/', $value) ? max($min, min($max, (int) $value)) : $default;
        };
        $list = static function (string $key, string $pattern) use ($raw): array {
            $items = [];
            foreach (explode(',', strtolower($raw[$key] ?? '')) as $item) {
                $item = trim($item);
                if ($item !== '' && preg_match($pattern, $item)) {
                    $items[] = $item;
                }
            }

            return $items;
        };

        $ports = [25565, 25900];
        if (
            preg_match('/\A([0-9]{1,5})\s*-\s*([0-9]{1,5})\z/', $raw['splitter_ports'] ?? '', $m)
            && (int) $m[1] >= 1 && (int) $m[2] <= 65535 && (int) $m[1] <= (int) $m[2]
        ) {
            $ports = [(int) $m[1], (int) $m[2]];
        }

        return [
            'enabled' => in_array(strtolower($raw['splitter'] ?? ''), ['on', '1', 'yes', 'true'], true),
            'products' => array_map('intval', $list('splitter_products', '/\A[0-9]{1,9}\z/')),
            'clients' => array_map('intval', $list('splitter_clients', '/\A[0-9]{1,9}\z/')),
            'max_servers' => $int('splitter_max_servers', 10, 1, 50),
            'min_memory' => $int('splitter_min_memory', 1, 1, self::MAX_MB),
            'min_disk' => $int('splitter_min_disk', 1, 1, self::MAX_MB),
            'sub_cpu' => $int('splitter_sub_cpu', 999, 1, 100000),
            'sub_backups' => $int('splitter_sub_backups', 30, 0, 1000),
            'port_min' => $ports[0],
            'port_max' => $ports[1],
            'fallback_min_ports' => $int('splitter_fallback_min_ports', 12, 1, 10000),
            'hide_nests' => $list('splitter_hide_nests', self::UUID_PATTERN),
            'hide_eggs' => $list('splitter_hide_eggs', self::UUID_PATTERN),
        ];
    }

    public static function availableFor(array $settings, int $productId, int $clientId): bool
    {
        return $settings['enabled']
            && (empty($settings['products']) || in_array($productId, $settings['products'], true))
            && (empty($settings['clients']) || in_array($clientId, $settings['clients'], true));
    }

    /**
     * CPU limit of a split server: the configured value (999 by default), kept below the
     * plan's own CPU limit so the primary server always has the higher one.
     */
    public static function subCpu(array $settings, array $planLimits): int
    {
        $planCpu = (int) ($planLimits['cpu'] ?? 0);

        return $planCpu > 1 ? min($settings['sub_cpu'], $planCpu - 1) : $settings['sub_cpu'];
    }

    public static function subFeatureLimits(array $settings, array $planFeatureLimits): array
    {
        $limits = $planFeatureLimits;
        $limits['backups'] = min((int) ($planFeatureLimits['backups'] ?? 0), $settings['sub_backups']);

        return $limits;
    }

    // ─── Reading the panel ────────────────────────────────────────────────────

    /**
     * Reduce a panel server object to the typed fields the splitter uses.
     * Returns null when an identifier is missing or malformed.
     */
    public static function normalizeServer(array $raw): ?array
    {
        $uuid = self::uuidOrNull($raw['uuid'] ?? null);
        $owner = self::uuidOrNull($raw['owner']['uuid'] ?? null);
        $node = self::uuidOrNull($raw['node']['uuid'] ?? null);
        $egg = self::uuidOrNull($raw['egg']['uuid'] ?? null);
        $nest = self::uuidOrNull($raw['nest']['uuid'] ?? null);
        if ($uuid === null || $owner === null || $node === null || $egg === null) {
            return null;
        }

        $limits = is_array($raw['limits'] ?? null) ? $raw['limits'] : [];
        $ioWeight = $limits['io_weight'] ?? null;

        $featureLimits = [];
        foreach (is_array($raw['feature_limits'] ?? null) ? $raw['feature_limits'] : [] as $key => $value) {
            if (is_string($key) && (is_int($value) || is_bool($value) || is_string($value) || is_float($value))) {
                $featureLimits[$key] = $value;
            }
        }

        $allocation = is_array($raw['allocation'] ?? null) ? $raw['allocation'] : null;
        $ip = null;
        $address = null;
        if ($allocation !== null) {
            $rawIp = is_string($allocation['ip'] ?? null) ? $allocation['ip'] : '';
            $ip = filter_var($rawIp, FILTER_VALIDATE_IP) !== false ? $rawIp : null;
            $host = self::text($allocation['ip_alias'] ?? '', 255);
            if ($host === '') {
                $host = (string) $ip;
            }
            $port = (int) ($allocation['port'] ?? 0);
            if ($host !== '' && $port >= 1 && $port <= 65535) {
                $address = (strpos($host, ':') !== false ? '[' . $host . ']' : $host) . ':' . $port;
            }
        }

        $externalId = is_string($raw['external_id'] ?? null) ? $raw['external_id'] : '';

        $locked = null;
        if (!empty($raw['is_suspended'])) {
            $locked = 'suspended';
        } elseif (!empty($raw['is_transferring'])) {
            $locked = 'transferring';
        }

        return [
            'uuid' => $uuid,
            'external_id' => $externalId,
            'sub' => preg_match('/sub([1-9][0-9]{0,5})\z/', $externalId, $m) ? (int) $m[1] : null,
            'name' => self::text($raw['name'] ?? '', 1020),
            'owner' => $owner,
            'node' => $node,
            'egg' => ['uuid' => $egg, 'name' => self::text($raw['egg']['name'] ?? '', 255)],
            'nest' => ['uuid' => $nest, 'name' => self::text($raw['nest']['name'] ?? '', 255)],
            'limits' => [
                'cpu' => max(0, (int) ($limits['cpu'] ?? 0)),
                'memory' => max(0, (int) ($limits['memory'] ?? 0)),
                'memory_overhead' => max(0, (int) ($limits['memory_overhead'] ?? 0)),
                'swap' => max(-1, (int) ($limits['swap'] ?? 0)),
                'disk' => max(0, (int) ($limits['disk'] ?? 0)),
                'io_weight' => is_numeric($ioWeight) ? max(0, min(1000, (int) $ioWeight)) : null,
            ],
            'feature_limits' => $featureLimits,
            'ip' => $ip,
            'address' => $address,
            'locked' => $locked,
            'disk_used' => null,
        ];
    }

    /**
     * The split servers of a service: every server owned by $ownerUuid whose external id is
     * "<service id>sub<N>", ordered by N.
     */
    public static function subServers(CalagopusAPI $api, string $serviceId, string $ownerUuid): array
    {
        if (!ctype_digit($serviceId)) {
            throw new \InvalidArgumentException('Invalid service id.');
        }

        $pattern = '/\A' . preg_quote($serviceId, '/') . 'sub[1-9][0-9]{0,5}\z/';
        $subs = [];
        foreach ($api->getUserOwnedServers($ownerUuid) as $raw) {
            if (!is_array($raw) || !is_string($raw['external_id'] ?? null) || !preg_match($pattern, $raw['external_id'])) {
                continue;
            }
            $server = self::normalizeServer($raw);
            if ($server !== null && $server['sub'] !== null) {
                $subs[$server['sub']] = $server;
            }
        }
        ksort($subs);

        return array_values($subs);
    }

    /**
     * Load everything the splitter needs to show or change a service.
     *
     * @param array $planLimits Limits of the WHMCS plan (calagopus_BuildLimits()).
     * @throws SplitterException when the service cannot be split.
     */
    public static function load(CalagopusAPI $api, string $serviceId, array $planLimits, array $settings, ?array $knownPrimary = null): array
    {
        if (!ctype_digit($serviceId)) {
            throw new SplitterException('This service cannot be split.');
        }

        $plan = ['memory' => (int) ($planLimits['memory'] ?? 0), 'disk' => (int) ($planLimits['disk'] ?? 0)];
        if ($plan['memory'] < 1 || $plan['disk'] < 1) {
            throw new SplitterException('Plans with unlimited memory or disk cannot be split.');
        }

        // A page view has just fetched the server; a save always reads it again.
        $primary = $knownPrimary !== null ? self::normalizeServer($knownPrimary) : null;
        if ($primary === null || $primary['external_id'] !== $serviceId) {
            $rawPrimary = $api->getServerByExternalId($serviceId);
            $primary = is_array($rawPrimary) ? self::normalizeServer($rawPrimary) : null;
        }
        if ($primary === null || $primary['external_id'] !== $serviceId) {
            throw new SplitterException('The server for this service was not found.');
        }

        $servers = [$primary['uuid'] => $primary];
        foreach (self::subServers($api, $serviceId, $primary['owner']) as $sub) {
            $servers[$sub['uuid']] = $sub;
        }

        self::attachDiskUsage($api, $servers);

        $total = ['memory' => 0, 'disk' => 0];
        foreach ($servers as $server) {
            $total['memory'] += $server['limits']['memory'];
            $total['disk'] += $server['limits']['disk'];
        }

        $state = [
            'service_id' => $serviceId,
            'primary' => $primary['uuid'],
            'servers' => $servers,
            'plan' => $plan,
            'total' => $total,
            // Servers that already hold more than the plan (set by hand in the panel) keep it,
            // but the total can never grow through the splitter.
            'pool' => ['memory' => max($plan['memory'], $total['memory']), 'disk' => max($plan['disk'], $total['disk'])],
            'catalog' => self::catalog($api, $settings),
        ];
        $state['rev'] = self::revision($state);

        return $state;
    }

    /**
     * A fingerprint of everything a save depends on. A save is refused when it was prepared
     * against a different fingerprint (another tab, an admin change, a plan change).
     */
    public static function revision(array $state): string
    {
        $parts = [$state['service_id'], $state['primary'], $state['plan']];
        foreach ($state['servers'] as $server) {
            $parts[] = [
                $server['uuid'],
                $server['external_id'],
                $server['name'],
                $server['limits']['memory'],
                $server['limits']['disk'],
                $server['egg']['uuid'],
                $server['locked'],
            ];
        }

        return hash('sha256', (string) json_encode($parts, JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * Nests and eggs a client may choose from, with the egg defaults a new server needs.
     * Only uuid and name of each ever reach the browser (see clientState()).
     */
    public static function catalog(CalagopusAPI $api, array $settings): array
    {
        $cacheKey = 'calagopus_splitter_catalog_' . substr(hash('sha256', $api->getBaseUrl() . '|' . implode(',', $settings['hide_nests']) . '|' . implode(',', $settings['hide_eggs'])), 0, 32);

        if (self::$cacheGet !== null) {
            try {
                $cached = json_decode((string) (self::$cacheGet)($cacheKey), true);
                if (is_array($cached) && isset($cached['nests'], $cached['eggs']) && is_array($cached['nests']) && is_array($cached['eggs'])) {
                    return $cached;
                }
            } catch (\Throwable $e) {
                // No cache: fall through and ask the panel.
            }
        }

        $catalog = ['nests' => [], 'eggs' => []];
        foreach ($api->getNestsWithEggs() as $group) {
            $nestUuid = self::uuidOrNull($group['nest']['uuid'] ?? null);
            if ($nestUuid === null || in_array($nestUuid, $settings['hide_nests'], true) || !is_array($group['eggs'] ?? null)) {
                continue;
            }

            $eggs = [];
            foreach ($group['eggs'] as $egg) {
                $eggUuid = self::uuidOrNull($egg['uuid'] ?? null);
                if ($eggUuid === null || in_array($eggUuid, $settings['hide_eggs'], true)) {
                    continue;
                }

                $images = is_array($egg['docker_images'] ?? null) ? array_values($egg['docker_images']) : [];
                $image = is_string($images[0] ?? null) ? trim($images[0]) : '';

                $commands = is_array($egg['startup_commands'] ?? null) ? $egg['startup_commands'] : [];
                $startup = $egg['startup'] ?? $commands['Default'] ?? (array_values($commands)[0] ?? '');
                $startup = is_string($startup) ? $startup : '';

                $name = self::text($egg['name'] ?? '', 255);
                // The panel refuses a server without an image or startup command.
                if ($name === '' || strlen($image) < 2 || strlen($image) > 255 || $startup === '' || strlen($startup) > 8192) {
                    continue;
                }

                $eggs[] = ['uuid' => $eggUuid, 'name' => $name];
                $catalog['eggs'][$eggUuid] = [
                    'uuid' => $eggUuid,
                    'name' => $name,
                    'nest' => $nestUuid,
                    'image' => $image,
                    'startup' => $startup,
                ];
            }

            if ($eggs) {
                usort($eggs, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));
                $catalog['nests'][] = [
                    'uuid' => $nestUuid,
                    'name' => self::text($group['nest']['name'] ?? '', 255),
                    'eggs' => $eggs,
                ];
            }
        }

        if (self::$cacheSet !== null && $catalog['nests']) {
            try {
                (self::$cacheSet)($cacheKey, (string) json_encode($catalog, JSON_INVALID_UTF8_SUBSTITUTE), self::CATALOG_TTL);
            } catch (\Throwable $e) {
                // Caching is optional.
            }
        }

        return $catalog;
    }

    /**
     * What the browser is given: named fields only.
     */
    public static function clientState(array $state, array $settings): array
    {
        $servers = [];
        foreach ($state['servers'] as $server) {
            $servers[] = [
                'id' => $server['uuid'],
                'name' => $server['name'],
                'memory' => $server['limits']['memory'],
                'disk' => $server['limits']['disk'],
                'diskUsed' => $server['disk_used'],
                'egg' => $server['egg']['uuid'],
                'eggName' => $server['egg']['name'],
                'nest' => $server['nest']['uuid'],
                'nestName' => $server['nest']['name'],
                'address' => $server['address'],
                'primary' => $server['uuid'] === $state['primary'],
                'locked' => $server['locked'],
            ];
        }

        return [
            'rev' => $state['rev'],
            'pool' => $state['pool'],
            'plan' => $state['plan'],
            'min' => ['memory' => $settings['min_memory'], 'disk' => $settings['min_disk']],
            'maxServers' => $settings['max_servers'],
            'nameHelp' => self::NAME_HELP,
            'servers' => $servers,
            'nests' => $state['catalog']['nests'],
        ];
    }

    // ─── Validating a save ────────────────────────────────────────────────────

    /**
     * Validate a save request against the state loaded from the panel and turn it into an
     * ordered list of operations. Makes no API call and changes nothing.
     *
     * $input is what the browser sent, decoded from JSON, and is treated as hostile:
     *   {rev, primary, servers: [{id|null, name, memory, disk, egg}], delete: [id]}
     *
     * @return array ['ops' => [...]] on success, or ['errors' => [[row, field, message]], 'stale' => bool].
     */
    public static function plan(array $state, array $settings, $input): array
    {
        $invalid = ['errors' => [self::error('The request was not understood. Reload the page and try again.')], 'stale' => false];
        $stale = ['errors' => [self::error('Your servers changed since this page was loaded. The list below is up to date; please make your changes again.')], 'stale' => true];

        if (!is_array($input) || array_diff(array_keys($input), ['rev', 'primary', 'servers', 'delete'])) {
            return $invalid;
        }

        $rev = $input['rev'] ?? null;
        if (!is_string($rev) || !preg_match('/\A[0-9a-f]{64}\z/', $rev)) {
            return $invalid;
        }
        if (!hash_equals($state['rev'], $rev)) {
            return $stale;
        }
        // WHMCS stops offering the splitter once a service is suspended. This covers the moment
        // in between (and a primary suspended by hand in the panel): otherwise a save could add
        // a server that is not suspended to a service that is.
        if ($state['servers'][$state['primary']]['locked'] === 'suspended') {
            return ['errors' => [self::error('This service is suspended and cannot be changed.')], 'stale' => false];
        }

        $rows = $input['servers'] ?? null;
        $delete = $input['delete'] ?? [];
        if (!self::isList($rows) || !self::isList($delete) || count($rows) > self::MAX_ROWS || count($delete) > self::MAX_ROWS) {
            return $invalid;
        }

        $current = $state['servers'];
        $errors = [];
        $seen = [];
        $kept = [];
        $created = [];
        $sum = ['memory' => 0, 'disk' => 0];
        $numbersValid = true;

        foreach ($rows as $index => $row) {
            if (!is_array($row) || array_diff(array_keys($row), ['id', 'name', 'memory', 'disk', 'egg'])) {
                return $invalid;
            }

            $existing = null;
            $id = $row['id'] ?? null;
            if ($id !== null) {
                // Only an id that is in the list loaded from the panel is accepted.
                if (!is_string($id) || !preg_match(self::UUID_PATTERN, $id) || !isset($current[$id]) || isset($seen[$id])) {
                    return $invalid;
                }
                $seen[$id] = true;
                $existing = $current[$id];
            }

            $name = $row['name'] ?? null;
            $egg = $row['egg'] ?? null;
            if (!is_string($name) || strlen($name) > 1024 || !is_string($egg) || !preg_match(self::UUID_PATTERN, $egg)) {
                return $invalid;
            }

            // A name that is sent back untouched is left alone, whatever characters it has;
            // a new or changed name has to match the allowed pattern.
            $nameChanged = $existing === null || $name !== $existing['name'];
            if ($nameChanged) {
                $name = preg_match('/[\x00-\x1F\x7F]/', $name) ? '' : trim((string) preg_replace('/ {2,}/u', ' ', $name));
                if (!preg_match(self::NAME_PATTERN, $name)) {
                    $errors[] = self::error(self::NAME_HELP, $index, 'name');
                }
            }

            $values = [];
            $resourceChanged = false;
            foreach (['memory' => 'memory', 'disk' => 'disk'] as $resource => $label) {
                $value = $row[$resource] ?? null;
                if (!is_int($value)) {
                    $errors[] = self::error('Enter a whole number of MB.', $index, $resource);
                    $numbersValid = false;
                    continue;
                }

                $changed = $existing === null || $value !== $existing['limits'][$resource];
                $resourceChanged = $resourceChanged || $changed;
                // 0 means "unlimited" on the panel, so it is never accepted, changed or not.
                $minimum = $changed ? $settings['min_' . $resource] : 1;
                if ($value < $minimum) {
                    $errors[] = self::error('Enter at least ' . $minimum . ' MB of ' . $label . '.', $index, $resource);
                    $numbersValid = false;
                    continue;
                }
                if ($value > self::MAX_MB || $value > $state['pool'][$resource]) {
                    $errors[] = self::error('That is more ' . $label . ' than your plan includes.', $index, $resource);
                    $numbersValid = false;
                    continue;
                }

                $values[$resource] = $value;
                $sum[$resource] += $value;
            }

            $eggChanged = $existing === null || $egg !== $existing['egg']['uuid'];
            if ($eggChanged && !isset($state['catalog']['eggs'][$egg])) {
                $errors[] = self::error('Choose a server type from the list.', $index, 'egg');
            }

            if ($existing !== null) {
                if ($existing['locked'] !== null && ($nameChanged || $resourceChanged || $eggChanged)) {
                    $errors[] = self::error('This server is ' . $existing['locked'] . ' and cannot be changed.', $index);
                }

                if (isset($values['disk']) && $values['disk'] < $existing['limits']['disk']) {
                    if ($existing['disk_used'] === null) {
                        $errors[] = self::error('Disk usage is not available right now, so disk cannot be reduced. Try again later.', $index, 'disk');
                    } elseif ($values['disk'] < $existing['disk_used']) {
                        $errors[] = self::error('This server already uses ' . $existing['disk_used'] . ' MB of disk.', $index, 'disk');
                    }
                }

                $kept[$id] = [
                    'name' => $nameChanged ? $name : null,
                    'egg' => $eggChanged ? $egg : null,
                    'memory' => $values['memory'] ?? null,
                    'disk' => $values['disk'] ?? null,
                ];
            } else {
                $created[] = ['name' => $name, 'egg' => $egg, 'memory' => $values['memory'] ?? null, 'disk' => $values['disk'] ?? null];
            }
        }

        $deletes = [];
        foreach ($delete as $id) {
            if (!is_string($id) || !preg_match(self::UUID_PATTERN, $id) || !isset($current[$id]) || isset($seen[$id])) {
                return $invalid;
            }
            $seen[$id] = true;

            if ($id === $state['primary']) {
                $errors[] = self::error('The primary server cannot be deleted. Make another server the primary first, save, then delete this one.');
            } elseif ($current[$id]['locked'] !== null) {
                $errors[] = self::error('"' . $current[$id]['name'] . '" is ' . $current[$id]['locked'] . ' and cannot be deleted.');
            }
            $deletes[] = $id;
        }

        // Every server of the service must be accounted for, so nothing is changed by omission.
        if (count($seen) !== count($current)) {
            return $stale;
        }

        $primary = $input['primary'] ?? null;
        if (!is_string($primary) || !preg_match(self::UUID_PATTERN, $primary) || !isset($kept[$primary])) {
            return $invalid;
        }
        if ($primary !== $state['primary'] && ($current[$primary]['locked'] !== null || $current[$state['primary']]['locked'] !== null)) {
            $errors[] = self::error('The primary server cannot be changed while one of the two servers is suspended or transferring.');
        }

        if ($created && count($kept) + count($created) > $settings['max_servers']) {
            $errors[] = self::error('You can have at most ' . $settings['max_servers'] . ' servers.');
        }

        if ($numbersValid) {
            foreach (['memory' => 'Memory', 'disk' => 'Disk'] as $resource => $label) {
                if ($sum[$resource] > $state['pool'][$resource]) {
                    $errors[] = self::error($label . ' is over by ' . ($sum[$resource] - $state['pool'][$resource]) . ' MB.');
                }
            }
        }

        if ($errors) {
            return ['errors' => $errors, 'stale' => false];
        }

        // Order: shrink, delete, grow, create, change primary. The total never exceeds the pool
        // at any point, and a failure part-way leaves free space rather than extra resources.
        $shrink = [];
        $grow = [];
        foreach ($kept as $id => $want) {
            $have = $current[$id]['limits'];
            $down = $want['memory'] < $have['memory'] || $want['disk'] < $have['disk'];
            $up = $want['memory'] > $have['memory'] || $want['disk'] > $have['disk'];
            $other = array_filter(['name' => $want['name'], 'egg' => $want['egg']], static fn ($v): bool => $v !== null);

            if ($down || (!$up && $other)) {
                $shrink[] = ['type' => 'update', 'uuid' => $id, 'set' => $other + [
                    'memory' => min($want['memory'], $have['memory']),
                    'disk' => min($want['disk'], $have['disk']),
                ]];
                $other = [];
            }
            if ($up) {
                $grow[] = ['type' => 'update', 'uuid' => $id, 'set' => $other + ['memory' => $want['memory'], 'disk' => $want['disk']]];
            }
        }

        $ops = $shrink;
        foreach ($deletes as $id) {
            $ops[] = ['type' => 'delete', 'uuid' => $id];
        }
        $ops = array_merge($ops, $grow);
        foreach ($created as $server) {
            $ops[] = ['type' => 'create'] + $server;
        }
        if ($primary !== $state['primary']) {
            $ops[] = ['type' => 'primary', 'uuid' => $primary];
        }

        if (!$ops) {
            return ['errors' => [self::error('There is nothing to save.')], 'stale' => false];
        }

        return ['ops' => $ops];
    }

    // ─── Applying a save ──────────────────────────────────────────────────────

    /**
     * Run the operations produced by plan(). Stops at the first failure.
     *
     * @param array $context ['limits' => plan limits, 'feature_limits' => plan feature limits,
     *                        'start_on_completion' => bool, 'backup_configuration_uuid' => ?string]
     * @return array ['done' => [type => count], 'primary' => uuid of the primary afterwards, 'error' => ?string]
     */
    public static function apply(CalagopusAPI $api, array $state, array $settings, array $ops, array $context): array
    {
        $servers = $state['servers'];
        $primary = $state['primary'];
        $done = ['update' => 0, 'delete' => 0, 'create' => 0, 'primary' => 0];

        foreach ($ops as $op) {
            $label = $op['type'] === 'create' ? $op['name'] : ($servers[$op['uuid']]['name'] ?? '');

            try {
                switch ($op['type']) {
                    case 'update':
                        $servers[$op['uuid']] = self::applyUpdate($api, $servers[$op['uuid']], $op['set'], $state['catalog']);
                        break;

                    case 'delete':
                        $api->deleteServer($servers[$op['uuid']]['uuid'], false, true);
                        unset($servers[$op['uuid']]);
                        break;

                    case 'create':
                        $created = self::applyCreate($api, $state['service_id'], $servers[$primary], $servers, $op, $state['catalog'], $settings, $context);
                        $servers[$created['uuid']] = $created;
                        break;

                    case 'primary':
                        self::applyPrimary($api, $state['service_id'], $servers, $primary, $op['uuid'], $settings, $context);
                        $primary = $op['uuid'];
                        break;
                }
                $done[$op['type']]++;
            } catch (\Throwable $e) {
                self::log('apply:' . $op['type'], $op, $e->getMessage());

                $what = [
                    'update' => 'Could not update "' . $label . '".',
                    'delete' => 'Could not delete "' . $label . '".',
                    'create' => 'Could not create "' . $label . '".',
                    'primary' => 'Could not change the primary server.',
                ][$op['type']];
                // Only a message written by this module is shown; panel error text is logged, not relayed.
                $why = $e instanceof SplitterException ? ' ' . $e->getMessage() : '';

                return [
                    'done' => $done,
                    'primary' => $primary,
                    'error' => $what . $why . ' Any changes after it were not made. The list below shows the current state.',
                ];
            }
        }

        return ['done' => $done, 'primary' => $primary, 'error' => null];
    }

    private static function applyUpdate(CalagopusAPI $api, array $server, array $set, array $catalog): array
    {
        $payload = ['limits' => self::limitsPayload($server, ['memory' => $set['memory'], 'disk' => $set['disk']])];

        if (isset($set['name'])) {
            $payload['name'] = $set['name'];
        }
        if (isset($set['egg'])) {
            $egg = $catalog['eggs'][$set['egg']];
            $payload['egg_uuid'] = $egg['uuid'];
            $payload['image'] = $egg['image'];
            $payload['startup'] = $egg['startup'];
        }

        $api->updateServer($server['uuid'], $payload);

        $server['limits']['memory'] = $set['memory'];
        $server['limits']['disk'] = $set['disk'];
        if (isset($set['name'])) {
            $server['name'] = $set['name'];
        }
        if (isset($set['egg'])) {
            $server['egg'] = ['uuid' => $egg['uuid'], 'name' => $egg['name']];
        }

        return $server;
    }

    private static function applyCreate(CalagopusAPI $api, string $serviceId, array $primary, array $servers, array $op, array $catalog, array $settings, array $context): array
    {
        $egg = $catalog['eggs'][$op['egg']];
        $number = self::freeSubNumber($api, $serviceId, self::nextSubNumber($servers));
        $taken = [];

        $limits = [
            'cpu' => self::subCpu($settings, $context['limits']),
            'memory' => $op['memory'],
            'memory_overhead' => 0,
            'swap' => max(-1, (int) ($context['limits']['swap'] ?? 0)),
            'disk' => $op['disk'],
        ];
        if (isset($context['limits']['io_weight'])) {
            $limits['io_weight'] = (int) $context['limits']['io_weight'];
        }

        for ($attempt = 0; $attempt < 4; $attempt++) {
            $allocation = self::pickAllocation(self::freeAllocations($api, $primary['node']), $primary['ip'], $settings['port_min'], $settings['port_max'], $taken, $settings['fallback_min_ports']);
            if ($allocation === null) {
                throw new SplitterException('There is no free port on this node right now. Please contact support.');
            }

            $payload = [
                'node_uuid' => $primary['node'],
                'owner_uuid' => $primary['owner'],
                'egg_uuid' => $egg['uuid'],
                'allocation_uuid' => $allocation['uuid'],
                'allocation_uuids' => [],
                'start_on_completion' => !empty($context['start_on_completion']),
                'skip_installer' => false,
                'external_id' => $serviceId . 'sub' . $number,
                'name' => $op['name'],
                'limits' => $limits,
                'pinned_cpus' => [],
                'startup' => $egg['startup'],
                'image' => $egg['image'],
                'hugepages_passthrough_enabled' => false,
                'kvm_passthrough_enabled' => false,
                'feature_limits' => self::subFeatureLimits($settings, $context['feature_limits']),
                'variables' => [],
            ];
            if (!empty($context['backup_configuration_uuid']) && self::uuidOrNull($context['backup_configuration_uuid']) !== null) {
                $payload['backup_configuration_uuid'] = $context['backup_configuration_uuid'];
            }

            try {
                $created = self::normalizeServer($api->createServer($payload));
            } catch (\Exception $e) {
                // 409: the port was taken in the meantime. Try the next one.
                if ($e->getCode() !== 409) {
                    if ($e->getCode() === 400) {
                        throw new SplitterException('The panel does not allow this server type to be created with its default settings.');
                    }
                    throw $e;
                }
                $taken[] = $allocation['uuid'];
                continue;
            }

            if ($created === null) {
                throw new \RuntimeException('Created server could not be read back.');
            }

            return $created;
        }

        throw new SplitterException('There is no free port on this node right now. Please contact support.');
    }

    /**
     * Swap the primary: the old primary becomes "<service id>sub<N>" with the split-server CPU
     * limit, the new one takes "<service id>" with the plan's CPU limit. Nothing else moves:
     * memory, disk, memory overhead and the feature limits (databases, backups, schedules,
     * allocations) stay with each server as they were. The old primary gives its id up first,
     * so two servers never carry the service id at the same time (the panel would not stop
     * that); if the second step fails the first is undone so the service is not left without
     * a primary.
     */
    private static function applyPrimary(CalagopusAPI $api, string $serviceId, array &$servers, string $oldUuid, string $newUuid, array $settings, array $context): void
    {
        $old = $servers[$oldUuid];
        $new = $servers[$newUuid];
        $number = self::freeSubNumber($api, $serviceId, self::nextSubNumber($servers));
        $subLimits = ['cpu' => self::subCpu($settings, $context['limits'])];

        $api->updateServer($old['uuid'], [
            'external_id' => $serviceId . 'sub' . $number,
            'limits' => self::limitsPayload($old, $subLimits),
        ]);

        $primaryLimits = ['cpu' => max(0, (int) ($context['limits']['cpu'] ?? 0))];

        try {
            $api->updateServer($new['uuid'], [
                'external_id' => $serviceId,
                'limits' => self::limitsPayload($new, $primaryLimits),
            ]);
        } catch (\Exception $e) {
            try {
                $api->updateServer($old['uuid'], [
                    'external_id' => $serviceId,
                    'limits' => self::limitsPayload($old, []),
                ]);
            } catch (\Exception $rollback) {
                self::log('primary:rollback-failed', ['service' => $serviceId, 'old' => $old['uuid'], 'new' => $new['uuid']], $rollback->getMessage());
            }
            throw $e;
        }

        $servers[$oldUuid]['external_id'] = $serviceId . 'sub' . $number;
        $servers[$oldUuid]['sub'] = $number;
        $servers[$oldUuid]['limits'] = array_merge($old['limits'], $subLimits);
        $servers[$newUuid]['external_id'] = $serviceId;
        $servers[$newUuid]['sub'] = null;
        $servers[$newUuid]['limits'] = array_merge($new['limits'], $primaryLimits);
    }

    // ─── Plan changes (upgrade / downgrade) ───────────────────────────────────

    /**
     * Everything a plan change needs for a service that has split servers: the primary, its
     * split servers and the memory and disk each of them should have under $planLimits.
     * Returns null when the service is not split, so it is treated like any other service.
     *
     * @param array $rawPrimary The primary as the panel returned it.
     * @return array|null ['primary' => server, 'subs' => [server, ...], 'shares' => rebalanceForPlan()]
     */
    public static function planChange(CalagopusAPI $api, string $serviceId, array $rawPrimary, array $planLimits): ?array
    {
        $primary = self::normalizeServer($rawPrimary);
        if ($primary === null) {
            return null;
        }
        $subs = self::subServers($api, $serviceId, $primary['owner']);
        if (!$subs) {
            return null;
        }

        // What is stored on each server only matters when disk has to be taken away.
        $disk = (int) ($planLimits['disk'] ?? 0);
        $held = $primary['limits']['disk'];
        foreach ($subs as $sub) {
            $held += $sub['limits']['disk'];
        }
        if ($disk >= 1 && $held > $disk) {
            $servers = [$primary['uuid'] => $primary];
            foreach ($subs as $sub) {
                $servers[$sub['uuid']] = $sub;
            }
            self::attachDiskUsage($api, $servers);
            $primary = $servers[$primary['uuid']];
            unset($servers[$primary['uuid']]);
            $subs = array_values($servers);
        }

        return ['primary' => $primary, 'subs' => $subs, 'shares' => self::rebalanceForPlan($primary, $subs, $planLimits)];
    }

    /**
     * Memory and disk each server should have after the plan changed to $planLimits, so that
     * primary and split servers together hold exactly the plan again.
     *
     * While everything still fits (an upgrade, or a downgrade that only takes away what no
     * server was given), split servers keep what they have and the primary takes the rest.
     * When it no longer fits, every server, the primary included, gives up the same share.
     * Disk is taken from the unused part first: no server goes below what it has stored
     * ('disk_used' in MB, null when unknown) as long as the new plan can hold what all of
     * them have stored together.
     *
     * @return array ['primary' => [memory, disk], 'subs' => [uuid => [memory, disk]]] (subs: changed ones only)
     */
    public static function rebalanceForPlan(array $primary, array $subs, array $planLimits): array
    {
        $result = ['primary' => [], 'subs' => []];
        $subs = array_values($subs);

        foreach (['memory', 'disk'] as $resource) {
            $plan = (int) ($planLimits[$resource] ?? 0);
            $subTotal = 0;
            foreach ($subs as $sub) {
                $subTotal += $sub['limits'][$resource];
            }

            // Unlimited plan (0): the primary is unlimited, the split servers stay as they are.
            if ($plan < 1) {
                $result['primary'][$resource] = 0;
                continue;
            }
            // Everything still fits: the primary takes what the split servers leave.
            if ($primary['limits'][$resource] + $subTotal <= $plan && $subTotal < $plan) {
                $result['primary'][$resource] = $plan - $subTotal;
                continue;
            }

            $sizes = [];
            $floors = [];
            foreach (array_merge([$primary], $subs) as $i => $server) {
                $sizes[$i] = max(1, $server['limits'][$resource]);
                $used = $resource === 'disk' ? ($server['disk_used'] ?? null) : null;
                $floors[$i] = $used === null ? 0 : max(0, min($sizes[$i], (int) $used));
            }
            $values = self::shrinkToFit($sizes, $floors, $plan);

            $result['primary'][$resource] = $values[0];
            foreach ($subs as $i => $sub) {
                if ($values[$i + 1] !== $sub['limits'][$resource]) {
                    $result['subs'][$sub['uuid']][$resource] = $values[$i + 1];
                }
            }
        }

        foreach ($subs as $sub) {
            if (isset($result['subs'][$sub['uuid']])) {
                $result['subs'][$sub['uuid']] += ['memory' => $sub['limits']['memory'], 'disk' => $sub['limits']['disk']];
            }
        }

        return $result;
    }

    /**
     * Shrink $sizes (each at least 1, together more than $total) so that they add up to
     * $total: every size keeps its floor and the same share of what it has above it. Nothing
     * grows and nothing goes below 1. When the floors cannot be kept (together with at least
     * 1 for everyone they are more than $total) they are dropped and every size keeps the
     * same share of itself. What rounding leaves over is handed out one megabyte at a time,
     * starting with the first size (the primary). The result never adds up to more than
     * $total unless $total is smaller than the number of sizes.
     *
     * @param int[] $sizes  list
     * @param int[] $floors list, same keys, 0 <= floor <= size
     * @return int[] same keys as $sizes
     */
    public static function shrinkToFit(array $sizes, array $floors, int $total): array
    {
        $have = array_sum($sizes);
        $spread = static function (array $floors) use ($sizes, $have, $total): ?array {
            $kept = array_sum($floors);
            if ($kept > $total || $kept >= $have) {
                return null;
            }
            $values = [];
            foreach ($sizes as $i => $size) {
                $values[$i] = $floors[$i] + intdiv(($size - $floors[$i]) * ($total - $kept), $have - $kept);
            }

            return min($values) >= 1 ? $values : null;
        };

        // As asked; if that leaves a server with nothing, with a floor of at least 1 for each;
        // if the floors do not fit at all, without them.
        $values = $spread($floors)
            ?? $spread(array_map(static fn (int $floor): int => max(1, $floor), $floors))
            ?? array_map(static fn (int $size): int => max(1, intdiv($size * $total, max(1, $have))), $sizes);

        $left = $total - array_sum($values);
        foreach ($sizes as $i => $size) {
            if ($left < 1) {
                break;
            }
            $extra = min($left, $size - $values[$i]);
            if ($extra > 0) {
                $values[$i] += $extra;
                $left -= $extra;
            }
        }
        // Sizes that were raised to the minimum of 1 can put the sum over: the largest pay.
        while ($left < 0) {
            $largest = array_search(max($values), $values, true);
            if ($values[$largest] <= 1) {
                break;
            }
            $take = min(-$left, $values[$largest] - 1);
            $values[$largest] -= $take;
            $left += $take;
        }

        return $values;
    }

    // ─── Helpers ──────────────────────────────────────────────────────────────

    /**
     * A complete limits object for a PATCH. The panel replaces every limit when "limits" is
     * sent, so the values that are not being changed are carried over from the server.
     */
    public static function limitsPayload(array $server, array $override): array
    {
        $limits = $server['limits'];
        $payload = [
            'cpu' => $limits['cpu'],
            'memory' => $limits['memory'],
            'memory_overhead' => $limits['memory_overhead'],
            'swap' => $limits['swap'],
            'disk' => $limits['disk'],
        ];
        if ($limits['io_weight'] !== null) {
            $payload['io_weight'] = $limits['io_weight'];
        }

        return array_merge($payload, $override);
    }

    /**
     * Choose the port for a new split server from the node's free allocations: the lowest
     * port in the configured range on the primary server's own IP, otherwise on the IP that
     * has the most free ports in that range (the node's shared IP), provided it has at least
     * $fallbackMin of them. A dedicated IP of somebody else is never picked that way.
     */
    public static function pickAllocation(array $free, ?string $primaryIp, int $portMin, int $portMax, array $exclude = [], int $fallbackMin = 1): ?array
    {
        $byIp = [];
        foreach ($free as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $uuid = self::uuidOrNull($raw['uuid'] ?? null);
            $ip = is_string($raw['ip'] ?? null) ? $raw['ip'] : '';
            $port = (int) ($raw['port'] ?? 0);
            if ($uuid === null || $ip === '' || $port < $portMin || $port > $portMax || in_array($uuid, $exclude, true)) {
                continue;
            }
            $byIp[$ip][] = ['uuid' => $uuid, 'ip' => $ip, 'port' => $port];
        }
        if (!$byIp) {
            return null;
        }

        if ($primaryIp !== null && isset($byIp[$primaryIp])) {
            $candidates = $byIp[$primaryIp];
        } else {
            // Another address is only used when it still has plenty of free ports, which is what
            // tells a shared address from a dedicated one (those only carry a handful of ports).
            ksort($byIp);
            $candidates = [];
            foreach ($byIp as $list) {
                if (count($list) >= $fallbackMin && count($list) > count($candidates)) {
                    $candidates = $list;
                }
            }
            if (!$candidates) {
                return null;
            }
        }

        usort($candidates, static fn (array $a, array $b): int => $a['port'] <=> $b['port']);

        return $candidates[0];
    }

    private static function freeAllocations(CalagopusAPI $api, string $nodeUuid): array
    {
        $all = [];
        for ($page = 1; $page <= 20; $page++) {
            $batch = $api->getAvailableAllocationsPage($nodeUuid, $page);
            if (!$batch) {
                break;
            }
            array_push($all, ...$batch);
            if (count($batch) < 100) {
                break;
            }
        }

        return $all;
    }

    /**
     * Disk use in MB (rounded up) per server, from each node's live usage. Left null when a
     * node cannot be reached; a disk limit can then not be reduced.
     */
    private static function attachDiskUsage(CalagopusAPI $api, array &$servers): void
    {
        $byNode = [];
        foreach ($servers as $uuid => $server) {
            if (!array_key_exists($server['node'], $byNode)) {
                try {
                    $byNode[$server['node']] = $api->getNodeServerResources($server['node']);
                } catch (\Exception $e) {
                    $byNode[$server['node']] = null;
                }
            }

            $usage = $byNode[$server['node']][$uuid] ?? null;
            if (is_array($usage) && is_numeric($usage['disk_bytes'] ?? null) && $usage['disk_bytes'] >= 0) {
                $servers[$uuid]['disk_used'] = (int) ceil($usage['disk_bytes'] / 1048576);
            }
        }
    }

    /**
     * The panel does not keep external ids unique, so this module has to: the first number
     * from $start on that no server on the panel uses yet, including servers the listing
     * of this service does not show (for example one that was moved to another owner).
     * Saves of one service never run at the same time (see the lock around a save).
     */
    private static function freeSubNumber(CalagopusAPI $api, string $serviceId, int $start): int
    {
        for ($number = max(1, $start); $number < $start + 50; $number++) {
            if ($api->getServerByExternalId($serviceId . 'sub' . $number) === null) {
                return $number;
            }
        }

        throw new \RuntimeException('No free split-server number.');
    }

    private static function nextSubNumber(array $servers): int
    {
        $highest = 0;
        foreach ($servers as $server) {
            $highest = max($highest, (int) $server['sub']);
        }

        return $highest + 1;
    }

    private static function error(string $message, ?int $row = null, ?string $field = null): array
    {
        return ['row' => $row, 'field' => $field, 'message' => $message];
    }

    private static function uuidOrNull($value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = strtolower($value);

        return preg_match(self::UUID_PATTERN, $value) ? $value : null;
    }

    /**
     * Panel text for display: a plain string without control characters, capped in length.
     */
    private static function text($value, int $maxBytes): string
    {
        if (!is_string($value)) {
            return '';
        }

        return substr(trim((string) preg_replace('/[\x00-\x1F\x7F]/', '', $value)), 0, $maxBytes);
    }

    private static function isList($value): bool
    {
        return is_array($value) && array_keys($value) === array_keys(array_values($value));
    }

    private static function log(string $action, $request, $response): void
    {
        if (self::$logger !== null) {
            try {
                (self::$logger)($action, $request, $response);
            } catch (\Throwable $e) {
                // Logging must never break a save.
            }
        }
    }
}
