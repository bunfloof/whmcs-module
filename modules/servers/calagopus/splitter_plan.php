<?php

/**
 * Plan endpoint for the Calagopus' Panel "Split servers" page.
 *
 * Calagopus Panel asks this file what a service has paid for. It outputs only the necessary:
 * memory, disk, CPU, swap, I/O weight and the four feature limits.
 *
 * Address:  https://foxomy.com/billing/modules/servers/calagopus/splitter_plan.php
 * Request:  POST with two form fields
 *             key       the shared key (see below)
 *             services  service ID numbers separated by commas, at most 50, may be empty
 * Answer:   {"services":[{"id":1234,"ok":true,"memory":8192,"disk":40960,"cpu":400,
 *             "swap":0,"io_weight":null,"allocations":1,"databases":2,"backups":5,
 *             "schedules":10},{"id":99,"ok":false,"reason":"not_found"}]}
 *           reason is one of: not_found, not_active, not_allowed, unlimited
 *
 * Key:
 *   Make up one long random text and put it in:
 *   1. Add a line   splitter_secret=<the text>   in the Access Hash of the Calagopus
 *   server entry in WHMCS (Setup > Servers) 
 *   2. In the splitter's settings page in Calagopus panel
 *
 */

// Always JSON
function splitter_plan_answer(int $status, array $body): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex');
        header('X-Content-Type-Options: nosniff');
    }
    echo json_encode($body);
    exit;
}

/** The splitter_secret line of an Access Hash (or null when there is none that is usable) */
function splitter_plan_secret(string $accessHash): ?string
{
    foreach (preg_split('/\R/', $accessHash) ?: [] as $line) {
        if (strpos($line, '=') === false) {
            continue;
        }
        [$name, $value] = explode('=', $line, 2);
        if (strtolower(trim($name)) === 'splitter_secret') {
            $value = trim($value);

            return preg_match('/\A[A-Za-z0-9_-]{32,128}\z/', $value) ? $value : null;
        }
    }

    return null;
}

/** Everything WHMCS knows about one service, the way it hands it to the module. */
function splitter_plan_params(int $serviceId): ?array
{
    try {
        if (class_exists('\\WHMCS\\Module\\Server')) {
            $module = new \WHMCS\Module\Server();
            if ($module->loadByServiceID($serviceId)) {
                $params = $module->buildParams();
                if (is_array($params) && $params) {
                    return $params;
                }
            }
        }
    } catch (\Throwable $e) {
        // fall through to the older way
    }

    try {
        if (!function_exists('ModuleBuildParams') && defined('ROOTDIR') && is_file(ROOTDIR . '/includes/modulefunctions.php')) {
            require_once ROOTDIR . '/includes/modulefunctions.php';
        }
        if (function_exists('ModuleBuildParams')) {
            $params = ModuleBuildParams($serviceId);
            if (is_array($params) && $params) {
                return $params;
            }
        }
    } catch (\Throwable $e) {
        // no params the service is answered as not found
    }

    return null;
}

/** A whole number within bounds, or null. */
function splitter_plan_int($value, int $min, int $max): ?int
{
    if (is_int($value) || (is_string($value) && preg_match('/\A-?[0-9]{1,12}\z/', $value))) {
        $value = (int) $value;

        return $value >= $min && $value <= $max ? $value : null;
    }

    return null;
}

// Collect anything WHMCS or PHP might print, so the answer stays clean JSON only
ob_start();

// 1. Sanitize request itself before anything is loaded
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    splitter_plan_answer(405, ['error' => 'method']);
}

$key = $_POST['key'] ?? null;
$list = $_POST['services'] ?? '';
if (!is_string($key) || !is_string($list)) {
    splitter_plan_answer(400, ['error' => 'request']);
}
if (!preg_match('/\A[A-Za-z0-9_-]{32,128}\z/', $key)) {
    usleep(300000);
    splitter_plan_answer(403, ['error' => 'forbidden']);
}
if ($list !== '' && !preg_match('/\A[1-9][0-9]{0,14}(,[1-9][0-9]{0,14}){0,49}\z/', $list)) {
    splitter_plan_answer(400, ['error' => 'request']);
}
$ids = $list === '' ? [] : array_values(array_unique(array_map('intval', explode(',', $list))));

// 2. WHMCS
$init = dirname(__DIR__, 3) . '/init.php';
if (!is_file($init)) {
    splitter_plan_answer(500, ['error' => 'setup']);
}

try {
    require_once $init;

    // Let WHMCS load the module its own way first, so the file is never loaded twice
    if (!function_exists('calagopus_BuildLimits') && class_exists('\\WHMCS\\Module\\Server')) {
        $loader = new \WHMCS\Module\Server();
        $loader->load('calagopus');
    }
    if (!function_exists('calagopus_BuildLimits')) {
        require_once __DIR__ . '/calagopus.php';
    }
} catch (\Throwable $e) {
    splitter_plan_answer(500, ['error' => 'setup']);
}

if (
    !class_exists('\\WHMCS\\Database\\Capsule')
    || !class_exists('\\WHMCS\\Module\\Server\\Calagopus\\Splitter')
    || !function_exists('calagopus_BuildLimits')
    || !function_exists('calagopus_BuildFeatureLimits')
) {
    splitter_plan_answer(500, ['error' => 'setup']);
}

try {
    // 3. Key
    $accessHashes = [];
    $secrets = [];
    foreach (\WHMCS\Database\Capsule::table('tblservers')->where('type', 'calagopus')->get(['id', 'accesshash']) as $row) {
        $accessHashes[(int) $row->id] = (string) $row->accesshash;
        $secret = splitter_plan_secret((string) $row->accesshash);
        if ($secret !== null) {
            $secrets[(int) $row->id] = $secret;
        }
    }

    $known = false;
    foreach ($secrets as $secret) {
        $known = hash_equals($secret, $key) || $known;
    }
    if (!$known) {
        usleep(300000);
        splitter_plan_answer(403, ['error' => 'forbidden']);
    }

    // 4. Services
    $rows = [];
    if ($ids) {
        $found = \WHMCS\Database\Capsule::table('tblhosting')
            ->join('tblproducts', 'tblproducts.id', '=', 'tblhosting.packageid')
            ->whereIn('tblhosting.id', $ids)
            ->where('tblproducts.servertype', 'calagopus')
            ->get(['tblhosting.id', 'tblhosting.userid', 'tblhosting.packageid', 'tblhosting.server', 'tblhosting.domainstatus']);
        foreach ($found as $row) {
            $rows[(int) $row->id] = $row;
        }
    }

    $services = [];
    foreach ($ids as $id) {
        $refuse = static function (string $reason) use (&$services, $id): void {
            $services[] = ['id' => $id, 'ok' => false, 'reason' => $reason];
        };

        $row = $rows[$id] ?? null;
        $serverId = $row ? (int) $row->server : 0;
        // Only the panel that holds this service's own key is told anything about it
        // A service on another server entry looks exactly like one that does not exist
        if (!$row || !isset($secrets[$serverId]) || !hash_equals($secrets[$serverId], $key)) {
            $refuse('not_found');
            continue;
        }
        if ((string) $row->domainstatus !== 'Active') {
            $refuse('not_active');
            continue;
        }

        $settings = \WHMCS\Module\Server\Calagopus\Splitter::settings($accessHashes[$serverId]);
        if (!\WHMCS\Module\Server\Calagopus\Splitter::availableFor($settings, (int) $row->packageid, (int) $row->userid)) {
            $refuse('not_allowed');
            continue;
        }

        $params = splitter_plan_params($id);
        if ($params === null) {
            $refuse('not_found');
            continue;
        }

        // The same two functions the module uses when it creates or changes the server, so the panel is told exactly what WHMCS itself would set
        $limits = calagopus_BuildLimits($params);
        $features = calagopus_BuildFeatureLimits($params);

        $memory = splitter_plan_int($limits['memory'] ?? null, 0, 16777216);
        $disk = splitter_plan_int($limits['disk'] ?? null, 0, 16777216);
        $cpu = splitter_plan_int($limits['cpu'] ?? null, 0, 1000000);
        $swap = splitter_plan_int($limits['swap'] ?? null, -1, 16777216);
        $ioWeight = array_key_exists('io_weight', $limits) ? splitter_plan_int($limits['io_weight'], 0, 1000) : null;
        $allocations = splitter_plan_int($features['allocations'] ?? null, 0, 100000);
        $databases = splitter_plan_int($features['databases'] ?? null, 0, 100000);
        $backups = splitter_plan_int($features['backups'] ?? null, 0, 100000);
        $schedules = splitter_plan_int($features['schedules'] ?? null, 0, 100000);

        if (
            $memory === null || $disk === null || $cpu === null || $swap === null
            || $allocations === null || $databases === null || $backups === null || $schedules === null
            || (array_key_exists('io_weight', $limits) && $ioWeight === null)
        ) {
            $refuse('not_found');
            continue;
        }
        if ($memory < 1 || $disk < 1) {
            $refuse('unlimited');
            continue;
        }

        $services[] = [
            'id' => $id,
            'ok' => true,
            'memory' => $memory,
            'disk' => $disk,
            'cpu' => $cpu,
            'swap' => $swap,
            'io_weight' => $ioWeight,
            'allocations' => $allocations,
            'databases' => $databases,
            'backups' => $backups,
            'schedules' => $schedules,
        ];
    }

    splitter_plan_answer(200, ['services' => $services]);
} catch (\Throwable $e) {
    // Never err error text because it could name tables or paths
    splitter_plan_answer(500, ['error' => 'internal']);
}
