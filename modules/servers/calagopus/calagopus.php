<?php

/**
 * Calagopus WHMCS Provisioning Module
 *
 * A server provisioning module for the Calagopus game server panel.
 * Similar to Pterodactyl but with support for custom/extension-added feature limits.
 *
 * @see https://calagopus.com
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly.');
}

require_once __DIR__ . '/lib/CalagopusAPI.php';
require_once __DIR__ . '/lib/Splitter.php';

use WHMCS\Database\Capsule;
use WHMCS\Module\Server\Calagopus\CalagopusAPI;
use WHMCS\Module\Server\Calagopus\Splitter;
use WHMCS\Module\Server\Calagopus\SplitterException;

/**
 * Build a CalagopusAPI instance from WHMCS server params.
 */
function calagopus_API(array $params): CalagopusAPI
{
    $url = ($params['serversecure'] ? 'https' : 'http') . '://' . $params['serverhostname'];
    if (!empty($params['serverport'])) {
        $url .= ':' . $params['serverport'];
    }

    return new CalagopusAPI($url, $params['serverpassword']);
}

/**
 * Parse the custom feature limits from the config field.
 * Format: "key1:value1,key2:value2" e.g. "plugins:5,worlds:3"
 */
function calagopus_ParseCustomFeatureLimits(string $raw): array
{
    $limits = [];
    $raw = trim($raw);
    if (empty($raw)) {
        return $limits;
    }

    $pairs = explode(',', $raw);
    foreach ($pairs as $pair) {
        $pair = trim($pair);
        if (str_contains($pair, ':')) {
            [$key, $value] = explode(':', $pair, 2);
            $key = trim($key);
            $value = trim($value);
            if ($key !== '') {
                if (is_numeric($value)) {
                    $limits[$key] = (int) $value;
                } else if (strtolower($value) === 'true' || strtolower($value) === 'false') {
                    $limits[$key] = filter_var($value, FILTER_VALIDATE_BOOLEAN);
                } else {
                    $limits[$key] = $value;
                }
            }
        }
    }

    return $limits;
}

/**
 * Parse egg environment variables from the config field.
 * Format: "VAR_NAME=value" per line.
 */
function calagopus_ParseVariables(string $raw): array
{
    $variables = [];
    $raw = trim($raw);
    if (empty($raw)) {
        return $variables;
    }

    $lines = explode("\n", $raw);
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line !== '' && str_contains($line, '=')) {
            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            $value = trim($value);
            if ($key !== '') {
                $variables[] = [
                    'env_variable' => $key,
                    'value' => $value,
                ];
            }
        }
    }

    return $variables;
}

/**
 * Generate a panel-safe username from client details.
 */
function calagopus_GenerateUsername(array $params): string
{
    $base = preg_replace('/[^a-zA-Z0-9_]/', '', $params['clientsdetails']['firstname'] . $params['clientsdetails']['lastname']);

    if (strlen($base) < 3) {
        $base = 'user';
    }

    $userId = (string)$params['clientsdetails']['userid'];

    $maxBaseLength = max(0, 14 - strlen($userId));
    $truncatedBase = substr($base, 0, $maxBaseLength);

    return strtolower($truncatedBase) . '_' . $userId;
}

function calagopus_MetaData(): array
{
    return [
        'DisplayName' => 'Calagopus',
        'APIVersion' => '1.1',
        'RequiresServer' => true,
    ];
}

function calagopus_ConfigOptions(): array
{
    // Note: WHMCS enforces a hard limit of 24 ConfigOptions per module.
    return [
        'nest_uuid' => [
            'FriendlyName' => 'Nest UUID',
            'Type' => 'text',
            'Size' => 40,
            'Description' => 'UUID of the nest containing the egg.',
        ],
        'egg_uuid' => [
            'FriendlyName' => 'Egg UUID',
            'Type' => 'text',
            'Size' => 40,
            'Description' => 'UUID of the egg to use for new servers.',
        ],
        'node_uuid' => [
            'FriendlyName' => 'Node UUID (optional)',
            'Type' => 'text',
            'Size' => 40,
            'Description' => 'Leave blank to use deploy mode with location_uuids.',
        ],
        'location_uuids' => [
            'FriendlyName' => 'Location UUIDs (deploy mode)',
            'Type' => 'text',
            'Size' => 80,
            'Description' => 'Comma-separated location UUIDs for auto-deploy. Used if Node UUID is blank.',
        ],
        'memory' => [
            'FriendlyName' => 'Memory (MB)',
            'Type' => 'text',
            'Size' => 10,
            'Default' => '1024',
        ],
        'swap' => [
            'FriendlyName' => 'Swap (MB)',
            'Type' => 'text',
            'Size' => 10,
            'Default' => '0',
        ],
        'disk' => [
            'FriendlyName' => 'Disk (MB)',
            'Type' => 'text',
            'Size' => 10,
            'Default' => '10240',
        ],
        'cpu' => [
            'FriendlyName' => 'CPU Limit (%)',
            'Type' => 'text',
            'Size' => 10,
            'Default' => '100',
        ],
        'memory_overhead' => [
            'FriendlyName' => 'Memory Overhead (MB)',
            'Type' => 'text',
            'Size' => 10,
            'Default' => '0',
        ],
        'io_weight' => [
            'FriendlyName' => 'IO Weight (10-1000, blank=default)',
            'Type' => 'text',
            'Size' => 10,
            'Default' => '',
        ],
        'allocations_limit' => [
            'FriendlyName' => 'Allocation Limit',
            'Type' => 'text',
            'Size' => 5,
            'Default' => '1',
        ],
        'database_limit' => [
            'FriendlyName' => 'Database Limit',
            'Type' => 'text',
            'Size' => 5,
            'Default' => '0',
        ],
        'backup_limit' => [
            'FriendlyName' => 'Backup Limit',
            'Type' => 'text',
            'Size' => 5,
            'Default' => '0',
        ],
        'schedule_limit' => [
            'FriendlyName' => 'Schedule Limit',
            'Type' => 'text',
            'Size' => 5,
            'Default' => '0',
        ],
        'custom_feature_limits' => [
            'FriendlyName' => 'Custom Feature Limits',
            'Type' => 'textarea',
            'Rows' => 3,
            'Cols' => 40,
            'Description' => 'Extension-added feature limits. Format: key:value per entry, comma-separated. E.g. "plugins:5,worlds:3"',
        ],
        'docker_image' => [
            'FriendlyName' => 'Docker Image (optional)',
            'Type' => 'text',
            'Size' => 60,
            'Description' => 'Override the egg default docker image. Leave blank for egg default.',
        ],
        'startup_command' => [
            'FriendlyName' => 'Startup Command (optional)',
            'Type' => 'text',
            'Size' => 80,
            'Description' => 'Override the egg default startup command. Leave blank for egg default.',
        ],
        'server_name_prefix' => [
            'FriendlyName' => 'Server Name Prefix',
            'Type' => 'text',
            'Size' => 20,
            'Default' => '',
            'Description' => 'Prefix for auto-generated server names. E.g. "MC-" → "MC-12345"',
        ],
        'variables' => [
            'FriendlyName' => 'Egg Variables',
            'Type' => 'textarea',
            'Rows' => 5,
            'Cols' => 60,
            'Description' => 'One per line: VAR_NAME=value',
        ],
        'skip_installer' => [
            'FriendlyName' => 'Skip Installer',
            'Type' => 'yesno',
            'Default' => '',
        ],
        'start_on_completion' => [
            'FriendlyName' => 'Start on Completion',
            'Type' => 'yesno',
            'Default' => 'on',
        ],
        'backup_configuration_uuid' => [
            'FriendlyName' => 'Backup Configuration UUID (optional)',
            'Type' => 'text',
            'Size' => 40,
        ],
        'hugepages_passthrough' => [
            'FriendlyName' => 'Hugepages Passthrough',
            'Type' => 'yesno',
            'Default' => '',
            'Description' => 'Mount /dev/hugepages into the container.',
        ],
        'kvm_passthrough' => [
            'FriendlyName' => 'KVM Passthrough',
            'Type' => 'yesno',
            'Default' => '',
            'Description' => 'Allow access to /dev/kvm inside the container.',
        ],
    ];
}

/**
 * Called by WHMCS when an admin saves module settings on the product configuration page.
 * Throw an exception to abort the save with a user-visible validation error.
 */
function calagopus_config_validate(array $params)
{
    $errors = [];

    // Required: Nest UUID and Egg UUID must always be set.
    if (empty(calagopus_Cfg($params, 1))) {
        $errors[] = 'Nest UUID is required.';
    }
    if (empty(calagopus_Cfg($params, 2))) {
        $errors[] = 'Egg UUID is required.';
    }

    // Required: at least one of Node UUID or Location UUIDs must be provided.
    if (empty(calagopus_Cfg($params, 3)) && empty(calagopus_Cfg($params, 4))) {
        $errors[] = 'Either Node UUID or Location UUIDs (deploy mode) must be provided.';
    }

    // Required numeric resource fields.
    $memory = calagopus_Cfg($params, 5, '1024');
    if (!is_numeric($memory) || (int) $memory <= 0) {
        $errors[] = 'Memory must be a positive integer (MB).';
    }

    $disk = calagopus_Cfg($params, 7, '10240');
    if (!is_numeric($disk) || (int) $disk <= 0) {
        $errors[] = 'Disk must be a positive integer (MB).';
    }

    $cpu = calagopus_Cfg($params, 8, '100');
    if (!is_numeric($cpu) || (int) $cpu < 0) {
        $errors[] = 'CPU limit must be a non-negative integer.';
    }

    // Optional numeric fields - validate format only if a value is provided.
    $swap = calagopus_Cfg($params, 6);
    if ($swap !== '' && (!is_numeric($swap) || (int) $swap < 0)) {
        $errors[] = 'Swap must be a non-negative integer (MB).';
    }

    $memOverhead = calagopus_Cfg($params, 9);
    if ($memOverhead !== '' && (!is_numeric($memOverhead) || (int) $memOverhead < 0)) {
        $errors[] = 'Memory Overhead must be a non-negative integer (MB).';
    }

    $ioWeight = calagopus_Cfg($params, 10);
    if ($ioWeight !== '' && (!is_numeric($ioWeight) || (int) $ioWeight < 10 || (int) $ioWeight > 1000)) {
        $errors[] = 'IO Weight must be an integer between 10 and 1000.';
    }

    foreach ([11 => 'Allocation Limit', 12 => 'Database Limit', 13 => 'Backup Limit', 14 => 'Schedule Limit'] as $n => $label) {
        $val = calagopus_Cfg($params, $n);
        if ($val !== '' && (!is_numeric($val) || (int) $val < 0)) {
            $errors[] = $label . ' must be a non-negative integer.';
        }
    }

    if (!empty($errors)) {
        throw new \Exception(implode(' ', $errors));
    }

    logModuleCall('calagopus', 'config_validate', [
        'nest_uuid'       => calagopus_Cfg($params, 1),
        'egg_uuid'        => calagopus_Cfg($params, 2),
        'node_uuid'       => calagopus_Cfg($params, 3),
        'location_uuids'  => calagopus_Cfg($params, 4),
    ], 'passed', null, [$params['serverpassword'] ?? '']);
}

function calagopus_TestConnection(array $params): array
{
    try {
        $api = calagopus_API($params);
        $result = $api->getLocations();
        logModuleCall('calagopus', 'TestConnection', ['hostname' => $params['serverhostname']], $result, null, [$params['serverpassword']]);
        return ['success' => true, 'error' => ''];
    } catch (\Exception $e) {
        logModuleCall('calagopus', 'TestConnection', ['hostname' => $params['serverhostname']], $e->getMessage(), $e->getTraceAsString(), [$params['serverpassword']]);
        return ['success' => false, 'error' => $e->getMessage()];
    }
}

// WHMCS enforces a hard limit of 24 ConfigOptions per module.
//  1=nest_uuid  2=egg_uuid  3=node_uuid  4=location_uuids
//  5=memory  6=swap  7=disk  8=cpu  9=memory_overhead  10=io_weight
// 11=allocations_limit  12=database_limit  13=backup_limit  14=schedule_limit
// 15=custom_feature_limits  16=docker_image  17=startup_command
// 18=server_name_prefix  19=variables  20=skip_installer
// 21=start_on_completion  22=backup_configuration_uuid
// 23=hugepages_passthrough  24=kvm_passthrough

function calagopus_Cfg(array $params, int $n, $default = ''): string
{
    return trim($params['configoption' . $n] ?? $default);
}

/**
 * Find a per-service override in the order WHMCS exposes them:
 * configurable options first, then custom fields. Each source is
 * checked against every provided name. Empty values are ignored.
 */
function calagopus_FindOverride(array $params, array $names): ?string
{
    foreach ([$params['configoptions'] ?? [], $params['customfields'] ?? []] as $source) {
        foreach ($names as $name) {
            if ($name !== null && $name !== '' && isset($source[$name]) && trim((string) $source[$name]) !== '') {
                return trim((string) $source[$name]);
            }
        }
    }

    return null;
}

/**
 * Resolve a module setting, allowing it to be overwritten per service.
 *
 * Priority: configurable option (FriendlyName, then key) → custom field
 * (FriendlyName, then key) → product config option → default.
 *
 * Keys that are not part of calagopus_ConfigOptions() (e.g. "pinned_cpus",
 * "server_name") can still be supplied via configurable options or custom
 * fields; they simply have no product-level fallback.
 */
function calagopus_GetOption(array $params, string $key, $default = ''): string
{
    $options = calagopus_ConfigOptions();

    $override = calagopus_FindOverride($params, [$options[$key]['FriendlyName'] ?? null, $key]);
    if ($override !== null) {
        return $override;
    }

    $index = array_search($key, array_keys($options), true);
    if ($index !== false) {
        $value = trim((string) ($params['configoption' . ($index + 1)] ?? ''));
        if ($value !== '') {
            return $value;
        }
    }

    return trim((string) $default);
}

/**
 * Resolve a yes/no setting. WHMCS sends "on" for checked product options,
 * while configurable options and custom fields commonly carry "1"/"yes"/"true".
 */
function calagopus_OptionEnabled(array $params, string $key): bool
{
    return in_array(strtolower(calagopus_GetOption($params, $key)), ['on', '1', 'yes', 'true'], true);
}

function calagopus_ParsePinnedCpus(string $raw): array
{
    return array_map('intval', array_filter(array_map('trim', explode(',', $raw)), 'is_numeric'));
}

function calagopus_BuildLimits(array $params): array
{
    $limits = [
        'cpu'             => (int) calagopus_GetOption($params, 'cpu', '100'),
        'memory'          => (int) calagopus_GetOption($params, 'memory', '1024'),
        'memory_overhead' => (int) calagopus_GetOption($params, 'memory_overhead', '0'),
        'swap'            => (int) calagopus_GetOption($params, 'swap', '0'),
        'disk'            => (int) calagopus_GetOption($params, 'disk', '10240'),
    ];

    $ioWeight = calagopus_GetOption($params, 'io_weight');
    if ($ioWeight !== '') {
        $limits['io_weight'] = (int) $ioWeight;
    }

    return $limits;
}

function calagopus_BuildFeatureLimits(array $params): array
{
    $featureLimits = [
        'allocations' => (int) calagopus_GetOption($params, 'allocations_limit', '1'),
        'databases'   => (int) calagopus_GetOption($params, 'database_limit', '0'),
        'backups'     => (int) calagopus_GetOption($params, 'backup_limit', '0'),
        'schedules'   => (int) calagopus_GetOption($params, 'schedule_limit', '0'),
    ];

    foreach (calagopus_ParseCustomFeatureLimits(calagopus_GetOption($params, 'custom_feature_limits')) as $key => $value) {
        $override = calagopus_FindOverride($params, [$key]);
        if ($override !== null) {
            if (is_numeric($override)) {
                $value = (int) $override;
            } elseif (in_array(strtolower($override), ['true', 'false'], true)) {
                $value = strtolower($override) === 'true';
            } else {
                $value = $override;
            }
        }
        $featureLimits[$key] = $value;
    }

    return $featureLimits;
}

/**
 * Build the egg variable payload: the product's "Egg Variables" textarea
 * provides the base values, and each egg variable can be overwritten by a
 * configurable option or custom field named after the variable's display
 * name or its environment variable name.
 */
function calagopus_ResolveVariables(CalagopusAPI $api, array $params, string $nestUuid, string $eggUuid): array
{
    $variables = [];
    foreach (calagopus_ParseVariables(calagopus_GetOption($params, 'variables')) as $variable) {
        $variables[$variable['env_variable']] = $variable['value'];
    }

    if ($nestUuid !== '' && $eggUuid !== '') {
        try {
            $eggVariables = $api->getEggVariables($nestUuid, $eggUuid);
        } catch (\Exception $e) {
            logModuleCall('calagopus', 'ResolveVariables', ['nest_uuid' => $nestUuid, 'egg_uuid' => $eggUuid], $e->getMessage());
            $eggVariables = [];
        }

        foreach ($eggVariables as $eggVariable) {
            $envName = $eggVariable['env_variable'] ?? '';
            if ($envName === '') {
                continue;
            }

            $override = calagopus_FindOverride($params, [$eggVariable['name'] ?? null, $envName]);
            if ($override !== null) {
                $variables[$envName] = $override;
            }
        }
    }

    $payload = [];
    foreach ($variables as $envName => $value) {
        $payload[] = [
            'env_variable' => $envName,
            'value' => $value,
        ];
    }

    return $payload;
}

// ─── Create Account (Provision Server) ────────────────────────────────────────

function calagopus_CreateAccount(array $params): string
{
    try {
        $api = calagopus_API($params);

        $existingServer = $api->getServerByExternalId((string) $params['serviceid']);
        if ($existingServer) {
            return 'Failed to create server because it already exists for this service (UUID: '
                . ($existingServer['uuid'] ?? 'unknown') . ').';
        }

        $externalUserId = (string) $params['clientsdetails']['userid'];
        $username = calagopus_GenerateUsername($params);

        $user = $api->findOrCreateUser(
            $externalUserId,
            $params['clientsdetails']['email'],
            $params['clientsdetails']['firstname'],
            $params['clientsdetails']['lastname'],
            $username
        );

        $nestUuid  = calagopus_GetOption($params, 'nest_uuid');
        $eggUuid   = calagopus_GetOption($params, 'egg_uuid');
        $nodeUuid  = calagopus_GetOption($params, 'node_uuid');
        $locationUuids = calagopus_GetOption($params, 'location_uuids');

        $egg = $api->getEgg($nestUuid, $eggUuid);

        $dockerImage = calagopus_GetOption($params, 'docker_image') ?: (array_values($egg['docker_images'])[0] ?? '');
        $startup = calagopus_GetOption($params, 'startup_command') ?: (isset($egg['startup'])
            ? $egg['startup'] : (isset($egg['startup_commands']['Default'])
                ? $egg['startup_commands']['Default']
                : (array_values($egg['startup_commands'])[0] ?? '')));

        $prefix = calagopus_GetOption($params, 'server_name_prefix');
        $serverName = calagopus_FindOverride($params, ['Server Name', 'server_name'])
            ?? (($prefix ? $prefix : 'Server-') . $params['serviceid']);

        $pinnedCpusRaw = calagopus_GetOption($params, 'pinned_cpus');
        $pinnedCpus = $pinnedCpusRaw !== '' ? calagopus_ParsePinnedCpus($pinnedCpusRaw) : [];

        $serverPayload = [
            'owner_uuid' => $user['uuid'],
            'egg_uuid' => $eggUuid,
            'start_on_completion' => calagopus_OptionEnabled($params, 'start_on_completion'),
            'skip_installer' => calagopus_OptionEnabled($params, 'skip_installer'),
            'external_id' => (string) $params['serviceid'],
            'name' => $serverName,
            'limits' => calagopus_BuildLimits($params),
            'pinned_cpus' => $pinnedCpus,
            'startup' => $startup,
            'image' => $dockerImage,
            'hugepages_passthrough_enabled' => calagopus_OptionEnabled($params, 'hugepages_passthrough'),
            'kvm_passthrough_enabled' => calagopus_OptionEnabled($params, 'kvm_passthrough'),
            'feature_limits' => calagopus_BuildFeatureLimits($params),
            'variables' => calagopus_ResolveVariables($api, $params, $nestUuid, $eggUuid),
        ];

        $backupConfigUuid = calagopus_GetOption($params, 'backup_configuration_uuid');
        if ($backupConfigUuid) {
            $serverPayload['backup_configuration_uuid'] = $backupConfigUuid;
        }

        // Deploy mode (auto) vs explicit node
        if ($nodeUuid) {
            $allocations = $api->getAvailableAllocations($nodeUuid);
            if (empty($allocations)) {
                return 'No available allocations on the selected node.';
            }

            $serverPayload['node_uuid'] = $nodeUuid;
            $serverPayload['allocation_uuid'] = $allocations[0]['uuid'];
            $serverPayload['allocation_uuids'] = [];

            $server = $api->createServer($serverPayload);
        } else {
            // Deploy mode: auto-select node and allocation
            $locations = array_map('trim', explode(',', $locationUuids));
            $serverPayload['deployment'] = [
                'location_uuids' => $locations,
                'allow_overallocation' => false,
            ];
            
            if (calagopus_OptionEnabled($params, 'dedicated_ip')) {
                // Any free 25565 port, which is what the order form's stock check counts.
                // 'dedicated' => true would also demand an IP that no other server is on.
                $serverPayload['deployment']['allocations'] = [
                    'dedicated' => false,
                    'primary' => ['start_port' => 25565, 'end_port' => 25565],
                    'additional' => [],
                ];
            }

            $server = $api->deployServer($serverPayload);
        }

        try {
            $command = 'UpdateClientProduct';
            $values = [
                'serviceid' => $params['serviceid'],
                'customfields' => base64_encode(serialize([
                    'Server UUID' => $server['uuid'],
                    'Server ID' => $server['uuid_short'] ?? '',
                ])),
                // WHMCS generates a hosting username/password for every service and puts it here
                // but its not used for calagopus so i just remove it
                'unset' => ['serviceusername', 'servicepassword'],
            ];
            localAPI($command, $values);
        } catch (\Exception $e) {
            // Non-fatal: server was created, custom field update failed
            logModuleCall('calagopus', 'StoreUUID', $values, $e->getMessage());
        }

        return 'success';
    } catch (\Exception $e) {
        logModuleCall('calagopus', __FUNCTION__, $params, $e->getMessage(), $e->getTraceAsString());
        return $e->getMessage();
    }
}

function calagopus_SuspendAccount(array $params): string
{
    return calagopus_SetSuspended($params, true);
}

function calagopus_UnsuspendAccount(array $params): string
{
    return calagopus_SetSuspended($params, false);
}

/**
 * Suspend or unsuspend the service's server together with its split servers
 * ("<service id>sub<N>"). The primary is handled first; a split server that fails is
 * reported so WHMCS shows the action as failed and it can be run again.
 */
function calagopus_SetSuspended(array $params, bool $suspended): string
{
    $locked = calagopus_BillingLock($params);
    try {
        $api = calagopus_API($params);
        $serverUuid = calagopus_GetServerUuid($api, $params);

        if (!$serverUuid) {
            return 'Server not found.';
        }

        $api->updateServer($serverUuid, ['suspended' => $suspended]);

        $failed = [];
        foreach (calagopus_SubServers($api, $params, $serverUuid) as $sub) {
            try {
                $api->updateServer($sub['uuid'], ['suspended' => $suspended]);
            } catch (\Exception $e) {
                $failed[] = $sub['external_id'];
            }
        }

        if ($failed) {
            return 'The primary server was ' . ($suspended ? 'suspended' : 'unsuspended')
                . ', but these split servers failed: ' . implode(', ', $failed) . '. Run the command again.';
        }

        return 'success';
    } catch (\Exception $e) {
        logModuleCall('calagopus', $suspended ? 'SuspendAccount' : 'UnsuspendAccount', $params, $e->getMessage(), $e->getTraceAsString());
        return $e->getMessage();
    } finally {
        calagopus_BillingUnlock($params, $locked);
    }
}

function calagopus_TerminateAccount(array $params): string
{
    $locked = calagopus_BillingLock($params);
    try {
        $api = calagopus_API($params);
        $serverUuid = calagopus_GetServerUuid($api, $params);

        if (!$serverUuid) {
            return 'Server not found.';
        }

        // Split servers go first: they are found through the primary's owner, so the primary
        // is only deleted once none of them is left behind.
        foreach (calagopus_SubServers($api, $params, $serverUuid) as $sub) {
            $api->deleteServer($sub['uuid'], false, true);
        }

        $api->deleteServer($serverUuid, false, true);
        return 'success';
    } catch (\Exception $e) {
        logModuleCall('calagopus', __FUNCTION__, $params, $e->getMessage(), $e->getTraceAsString());
        return $e->getMessage();
    } finally {
        calagopus_BillingUnlock($params, $locked);
    }
}

/**
 * The split servers that belong to this service, as reduced by Splitter::normalizeServer().
 */
function calagopus_SubServers(CalagopusAPI $api, array $params, string $primaryUuid): array
{
    $primary = $api->getServer($primaryUuid);

    return Splitter::subServers($api, (string) (int) $params['serviceid'], (string) ($primary['owner']['uuid'] ?? ''));
}

function calagopus_ChangePackage(array $params): string
{
    $locked = calagopus_BillingLock($params);
    try {
        $api = calagopus_API($params);
        $serverUuid = calagopus_GetServerUuid($api, $params);

        if (!$serverUuid) {
            return 'Server not found.';
        }

        $limits = calagopus_BuildLimits($params);

        // A split service shares the plan, so the primary does not get the whole plan on top of
        // its split servers. While everything still fits, the split servers keep their memory
        // and disk and the primary takes the rest; when it no longer fits, every server gives
        // up the same share (Splitter::rebalanceForPlan). Split servers are done first, so the
        // servers together never hold more than the larger of the old and the new plan.
        $server = $api->getServer($serverUuid);
        $split = Splitter::planChange($api, (string) (int) $params['serviceid'], $server, $limits);
        if ($split !== null) {
            foreach ($split['subs'] as $sub) {
                if (isset($split['shares']['subs'][$sub['uuid']])) {
                    $api->updateServer($sub['uuid'], ['limits' => Splitter::limitsPayload($sub, $split['shares']['subs'][$sub['uuid']])]);
                }
            }
            $limits['memory'] = $split['shares']['primary']['memory'];
            $limits['disk'] = $split['shares']['primary']['disk'];
        }

        // The product's Docker image and egg settings only fit a server that runs the product's
        // egg. A primary that was given another egg in the server splitter keeps its own.
        $productEgg = strtolower(trim((string) calagopus_GetOption($params, 'egg_uuid')));
        $serverEgg = strtolower((string) ($server['egg']['uuid'] ?? ''));
        $ownEgg = $productEgg !== '' && $serverEgg !== '' && $serverEgg !== $productEgg;

        $updateData = [
            'limits' => $limits,
            'feature_limits' => calagopus_BuildFeatureLimits($params),
            'hugepages_passthrough_enabled' => calagopus_OptionEnabled($params, 'hugepages_passthrough'),
            'kvm_passthrough_enabled' => calagopus_OptionEnabled($params, 'kvm_passthrough'),
        ];

        $pinnedCpusRaw = calagopus_GetOption($params, 'pinned_cpus');
        if ($pinnedCpusRaw !== '') {
            $updateData['pinned_cpus'] = calagopus_ParsePinnedCpus($pinnedCpusRaw);
        }

        $dockerImage = calagopus_GetOption($params, 'docker_image');
        if ($dockerImage && !$ownEgg) {
            $updateData['image'] = $dockerImage;
        }

        $api->updateServer($serverUuid, $updateData);

        $variables = $ownEgg ? [] : calagopus_ResolveVariables(
            $api,
            $params,
            calagopus_GetOption($params, 'nest_uuid'),
            calagopus_GetOption($params, 'egg_uuid')
        );
        if (!empty($variables)) {
            $api->updateServerVariables($serverUuid, $variables);
        }

        return 'success';
    } catch (\Exception $e) {
        logModuleCall('calagopus', __FUNCTION__, $params, $e->getMessage(), $e->getTraceAsString());
        return $e->getMessage();
    } finally {
        calagopus_BillingUnlock($params, $locked);
    }
}

function calagopus_ClientArea(array $params): array
{
    $vars = [
        'server' => null,
        'panelUrl' => null,
        'error' => null,
        'splitter' => null,
    ];

    try {
        $api = calagopus_API($params);
        $serverUuid = calagopus_GetServerUuid($api, $params);

        if ($serverUuid) {
            $server = $api->getServer($serverUuid);
            $usage = calagopus_GetServerUsage($api, $server);

            $vars['panelUrl'] = $api->getServerUrl($serverUuid);
            $vars['server'] = [
                'name' => $server['name'] ?? '',
                'egg' => $server['egg']['name'] ?? '',
                'nest' => $server['nest']['name'] ?? '',
                'location' => $server['node']['location']['name'] ?? '',
                'address' => calagopus_FormatAddress($server['allocation'] ?? null),
                'state' => calagopus_DescribeState($server, $usage),
                'resources' => calagopus_DescribeResources($server['limits'] ?? [], $usage),
                'uptime' => ($usage['state'] ?? null) === 'running' ? calagopus_FormatUptime((int) ($usage['uptime'] ?? 0)) : null,
                'includes' => calagopus_DescribeIncludes($server['feature_limits'] ?? []),
            ];
            $vars['splitter'] = calagopus_SplitterView($api, $params, $server);
        }
    } catch (\Exception $e) {
        logModuleCall('calagopus', __FUNCTION__, ['serviceid' => $params['serviceid']], $e->getMessage(), $e->getTraceAsString());
        $vars['error'] = 'Unable to load server information from the panel.';
    }

    return [
        'tabOverviewModuleOutputTemplate' => 'templates/clientarea.tpl',
        'templateVariables' => $vars,
    ];
}

/**
 * Live power state and usage of the server from Wings, or null if the node can't be reached.
 */
function calagopus_GetServerUsage(CalagopusAPI $api, array $server): ?array
{
    if (empty($server['node']['uuid']) || empty($server['uuid'])) {
        return null;
    }

    try {
        return $api->getNodeServerResources($server['node']['uuid'])[$server['uuid']] ?? null;
    } catch (\Exception $e) {
        return null;
    }
}

/**
 * The server state the panel shows its owner, in the panel's order of precedence:
 * suspended, transferring, node maintenance, install/restore state, then the live power state.
 */
function calagopus_DescribeState(array $server, ?array $usage): ?array
{
    $installStates = [
        'installing' => ['Installing', 'info'],
        'install_failed' => ['Install Failed', 'danger'],
        'restoring_backup' => ['Restoring Backup', 'warning'],
        'backup_restore_failed' => ['Backup Restore Failed', 'danger'],
    ];
    $powerStates = [
        'running' => ['Running', 'success'],
        'starting' => ['Starting', 'warning'],
        'stopping' => ['Stopping', 'warning'],
        'offline' => ['Offline', 'secondary'],
    ];

    $state = match (true) {
        !empty($server['is_suspended']) => ['Suspended', 'danger'],
        !empty($server['is_transferring']) => ['Transferring', 'info'],
        !empty($server['node']['maintenance_enabled']) => ['Node Maintenance', 'danger'],
        isset($installStates[$server['status'] ?? '']) => $installStates[$server['status']],
        isset($powerStates[$usage['state'] ?? '']) => $powerStates[$usage['state']],
        default => null,
    };

    return $state === null ? null : ['label' => $state[0], 'color' => $state[1]];
}

/**
 * Memory, disk and CPU as "used" (live, if known) and "limit" display strings, plus the used
 * percentage when both are known. Memory and CPU use only count while the server is up; disk
 * use is shown whatever the power state.
 */
function calagopus_DescribeResources(array $limits, ?array $usage): array
{
    $isUp = in_array($usage['state'] ?? null, ['running', 'starting', 'stopping'], true);
    $formatBytes = fn (float $v): string => calagopus_FormatBytes($v);

    $resources = [
        'Memory' => [(int) ($limits['memory'] ?? 0) * 1048576, $isUp && isset($usage['memory_bytes']) ? (int) $usage['memory_bytes'] : null, $formatBytes],
        'Disk' => [(int) ($limits['disk'] ?? 0) * 1048576, isset($usage['disk_bytes']) ? (int) $usage['disk_bytes'] : null, $formatBytes],
        'CPU' => [(int) ($limits['cpu'] ?? 0), $isUp && isset($usage['cpu_absolute']) ? (float) $usage['cpu_absolute'] : null, fn (float $v): string => round($v, 1) . '%'],
    ];

    // Unknown values are left out rather than set to null, as WHMCS passes null template variables as "".
    $result = [];
    foreach ($resources as $label => [$limit, $used, $format]) {
        $result[$label] = ['limit' => $limit > 0 ? $format($limit) : 'Unlimited'];
        if ($used !== null) {
            $result[$label]['used'] = $format($used);
            if ($limit > 0) {
                $result[$label]['percent'] = (int) min(100, round($used / $limit * 100));
            }
        }
    }

    return $result;
}

/**
 * The primary allocation as host:port, preferring the alias like the panel does. IPv6 hosts
 * are bracketed so the result can be pasted into a game client.
 */
/**
 * Feature limits as label/value pairs: the built-in ones first, then any numeric limit an
 * extension adds, labelled from its key since the panel has no display names for them.
 */
function calagopus_DescribeIncludes(array $featureLimits): array
{
    $builtIn = [
        'databases' => 'Databases',
        'backups' => 'Backups',
        'allocations' => 'Ports',
        'schedules' => 'Schedules',
    ];

    $includes = [];
    foreach ($builtIn as $key => $label) {
        $includes[] = ['label' => $label, 'value' => (int) ($featureLimits[$key] ?? 0)];
    }

    foreach ($featureLimits as $key => $value) {
        if (!isset($builtIn[$key]) && (is_int($value) || is_float($value))) {
            $includes[] = ['label' => calagopus_HumanizeKey((string) $key), 'value' => $value];
        }
    }

    return $includes;
}

/**
 * "max_players", "max-players" and "maxPlayers" all become "Max players".
 */
function calagopus_HumanizeKey(string $key): string
{
    $words = preg_replace(['/([a-z\d])([A-Z])/', '/([A-Z]+)([A-Z][a-z])/', '/[_\-\s]+/'], ['$1 $2', '$1 $2', ' '], $key);

    return ucfirst(strtolower(trim($words)));
}

function calagopus_FormatAddress(?array $allocation): ?string
{
    if (empty($allocation)) {
        return null;
    }

    $host = ($allocation['ip_alias'] ?? '') ?: ($allocation['ip'] ?? '');
    if (str_contains($host, ':')) {
        $host = '[' . $host . ']';
    }

    return $host . ':' . ($allocation['port'] ?? '');
}

function calagopus_FormatBytes(float $bytes): string
{
    $units = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB'];
    $i = 0;
    while ($bytes >= 1024 && $i < count($units) - 1) {
        $bytes /= 1024;
        ++$i;
    }

    return rtrim(rtrim(number_format($bytes, 2, '.', ''), '0'), '.') . ' ' . $units[$i];
}

function calagopus_FormatUptime(int $milliseconds): string
{
    $minutes = intdiv($milliseconds, 60000);
    $days = intdiv($minutes, 1440);
    $hours = intdiv($minutes % 1440, 60);

    return match (true) {
        $days > 0 => sprintf('%dd %dh', $days, $hours),
        $hours > 0 => sprintf('%dh %dm', $hours, $minutes % 60),
        default => sprintf('%dm', $minutes),
    };
}

function calagopus_AdminCustomButtonArray(): array
{
    return [];
}

/**
 * Add the "Open in Panel" button to the top-right button group.
 */
function calagopus_LoginLink(array $params)
{
    if (($params['moduletype'] ?? '') !== 'calagopus') {
        return;
    }

    try {
        $api = calagopus_API($params);
        $serverUuid = calagopus_GetServerUuid($api, $params);
        if (!$serverUuid) {
            return;
        }

        $panelUrl = $api->getServerUrl($serverUuid);

        $button = '<a class="btn btn-primary text-uppercase"
                    href="' . htmlspecialchars($panelUrl) . '" target="_blank">
                    <i class="fas fa-sign-in fa-fw"></i>
                    Open in Panel
                  </a>';

        echo '<script>
            jQuery(document).ready(function($) {
                var link = `' . $button . '`;
                // Hide the default WHMCS login link trigger and add our button
                // to the same top-right button group.
                $("#btnLoginLinkTrigger").hide();
                var buttonGroup = $("#btnLoginLinkTrigger").parent();
                $(buttonGroup).prepend(link);
            });
          </script>';

        return $button;
    } catch (\Exception $e) {
        // Silently ignore
    }
}

function calagopus_AdminServicesTabFields(array $params): array
{
    try {
        $api = calagopus_API($params);
        $serverUuid = calagopus_GetServerUuid($api, $params);

        if (!$serverUuid) {
            return ['Server UUID' => 'Not found'];
        }

        $server = $api->getServer($serverUuid);

        $fields = [
            'Server UUID' => htmlspecialchars($server['uuid']),
            'Server Name' => htmlspecialchars($server['name']),
            'Node' => htmlspecialchars($server['node']['name'] ?? 'N/A'),
            'Owner' => htmlspecialchars(($server['owner']['name_first'] ?? '') . ' ' . ($server['owner']['name_last'] ?? '')),
            'Suspended' => $server['is_suspended'] ? 'Yes' : 'No',
        ];

        $primary = Splitter::normalizeServer($server);
        $subs = $primary ? Splitter::subServers($api, (string) (int) $params['serviceid'], $primary['owner']) : [];
        if ($subs) {
            $plan = calagopus_BuildLimits($params);
            $memory = $primary['limits']['memory'];
            $disk = $primary['limits']['disk'];
            $names = [];
            foreach ($subs as $sub) {
                $memory += $sub['limits']['memory'];
                $disk += $sub['limits']['disk'];
                $names[] = $sub['external_id'];
            }
            $fields['Split Servers'] = htmlspecialchars(
                count($subs) . ' (' . implode(', ', $names) . '). Allocated with the primary: '
                . $memory . ' of ' . $plan['memory'] . ' MB memory, ' . $disk . ' of ' . $plan['disk'] . ' MB disk in the plan.'
            );
        }

        return $fields;
    } catch (\Exception $e) {
        return ['Error' => htmlspecialchars($e->getMessage())];
    }
}

/**
 * Resolve the UUID of the server that exists on the panel for this service,
 * or null if none does. external_id (= serviceid) is the primary source of
 * truth; the custom field UUID is only a fallback and is verified before use.
 */
function calagopus_GetServerUuid(CalagopusAPI $api, array $params): ?string
{
    $server = $api->getServerByExternalId((string) $params['serviceid']);
    if (!empty($server['uuid'])) {
        return $server['uuid'];
    }

    // The custom field is a fallback for servers linked by hand. Its value is not trusted:
    // getServer() refuses anything that is not a UUID, and a server whose external id links
    // it to a different service is never accepted as this service's server.
    $fieldUuid = trim((string) ($params['customfields']['Server UUID'] ?? ''));
    if ($fieldUuid !== '') {
        try {
            $server = $api->getServer($fieldUuid);
            $externalId = (string) ($server['external_id'] ?? '');
            $serviceId = (string) (int) $params['serviceid'];
            $linkedHere = $externalId === '' || $externalId === $serviceId
                || preg_match('/\A' . preg_quote($serviceId, '/') . 'sub[0-9]+\z/', $externalId);
            if (!empty($server['uuid']) && $linkedHere) {
                return $server['uuid'];
            }
        } catch (\Exception $e) {
            // Stale, missing or malformed.
        }
    }

    return null;
}

// ─── Server splitter (client area) ────────────────────────────────────────────

/**
 * Module functions a client may call through clientarea.php?...&modop=custom&a=<name>.
 */
function calagopus_ClientAreaAllowedFunctions(): array
{
    return ['splitterSave'];
}

/**
 * AJAX endpoint of the server splitter. WHMCS has already checked that the service belongs
 * to the logged-in client; calagopus_SplitterHandleSave() checks everything again.
 */
function calagopus_splitterSave(array $params): array
{
    return ['jsonResponse' => calagopus_SplitterHandleSave($params)];
}

function calagopus_SplitterBoot(): void
{
    Splitter::$logger = static function (string $action, $request, $response): void {
        logModuleCall('calagopus', 'Splitter ' . $action, $request, $response);
    };

    if (class_exists('\WHMCS\TransientData')) {
        Splitter::$cacheGet = static function (string $key): ?string {
            $value = \WHMCS\TransientData::getInstance()->retrieve($key);

            return is_string($value) && $value !== '' ? $value : null;
        };
        Splitter::$cacheSet = static function (string $key, string $value, int $ttl): void {
            \WHMCS\TransientData::getInstance()->store($key, $value, $ttl);
        };
    }
}

/**
 * The WHMCS client the current session is acting as, or 0.
 */
function calagopus_SplitterClientId(): int
{
    if (class_exists('\WHMCS\Authentication\CurrentUser')) {
        try {
            $client = (new \WHMCS\Authentication\CurrentUser())->client();
            if ($client) {
                return (int) $client->id;
            }
        } catch (\Throwable $e) {
            // Fall back to the session.
        }
    }

    return (int) ($_SESSION['uid'] ?? 0);
}

/**
 * Whether the splitter may be used on this service right now: switched on for the server
 * entry (and product/client, if restricted), the session belongs to the service's owner,
 * and the service is Active.
 */
function calagopus_SplitterAllowed(array $params, array $settings): bool
{
    $serviceId = (int) ($params['serviceid'] ?? 0);
    $ownerId = (int) ($params['userid'] ?? $params['clientsdetails']['userid'] ?? 0);
    $productId = (int) ($params['pid'] ?? $params['packageid'] ?? 0);

    if ($serviceId < 1 || $ownerId < 1 || !Splitter::availableFor($settings, $productId, $ownerId)) {
        return false;
    }
    if (calagopus_SplitterClientId() !== $ownerId) {
        return false;
    }

    try {
        $status = Capsule::table('tblhosting')->where('id', $serviceId)->where('userid', $ownerId)->value('domainstatus');
    } catch (\Throwable $e) {
        return false;
    }

    return $status === 'Active';
}

/**
 * Per-session token that every splitter save must carry (in addition to WHMCS's own token).
 */
function calagopus_SplitterCsrf(): string
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return '';
    }

    $token = $_SESSION['calagopus_splitter_csrf'] ?? '';
    if (!is_string($token) || !preg_match('/\A[0-9a-f]{64}\z/', $token)) {
        $token = bin2hex(random_bytes(32));
        $_SESSION['calagopus_splitter_csrf'] = $token;
    }

    return $token;
}

function calagopus_SplitterClientState(array $state, array $settings, array $params): array
{
    $client = Splitter::clientState($state, $settings);
    $client['serviceId'] = (int) $params['serviceid'];
    $client['csrf'] = calagopus_SplitterCsrf();
    $client['token'] = function_exists('generate_token') ? (string) generate_token('plain') : '';

    return $client;
}

/**
 * Template variables for the splitter section of the client area, or null when the
 * splitter is not offered for this service.
 */
function calagopus_SplitterView(CalagopusAPI $api, array $params, ?array $server = null): ?array
{
    $settings = Splitter::settings((string) ($params['serveraccesshash'] ?? ''));
    if (!calagopus_SplitterAllowed($params, $settings)) {
        return null;
    }

    try {
        calagopus_SplitterBoot();
        $state = Splitter::load($api, (string) (int) $params['serviceid'], calagopus_BuildLimits($params), $settings, $server);
    } catch (SplitterException $e) {
        return null;
    } catch (\Exception $e) {
        logModuleCall('calagopus', 'Splitter view', ['serviceid' => $params['serviceid']], $e->getMessage(), $e->getTraceAsString());
        return ['error' => 'The server splitter is unavailable right now. Please try again later.'];
    }

    $css = (string) @file_get_contents(__DIR__ . '/assets/splitter.css');
    $js = (string) @file_get_contents(__DIR__ . '/assets/splitter.js');
    // Both are printed inside <style>/<script>; refuse a file that could close the tag.
    if ($css === '' || $js === '' || stripos($css, '</style') !== false || stripos($js, '</script') !== false) {
        return ['error' => 'The server splitter is unavailable right now. Please try again later.'];
    }

    return [
        'error' => null,
        // Printed into an HTML attribute by the template without further escaping.
        'state' => htmlspecialchars((string) json_encode(
            calagopus_SplitterClientState($state, $settings, $params),
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
        ), ENT_QUOTES, 'UTF-8'),
        'css' => $css,
        'js' => $js,
    ];
}

function calagopus_SplitterLock(int $serviceId, int $wait = 5): bool
{
    try {
        $row = Capsule::connection()->selectOne('SELECT GET_LOCK(?, ' . max(0, min(60, $wait)) . ') AS acquired', ['calagopus_splitter_' . $serviceId]);

        return $row !== null && (int) $row->acquired === 1;
    } catch (\Throwable $e) {
        return false;
    }
}

/**
 * Suspend, unsuspend, terminate and change package wait for a splitter save on the same
 * service to finish, and keep the next one out until they are done. Otherwise a save could
 * add a server just after the split servers were listed (it would escape a suspension or a
 * termination) or hand out memory against the old plan during a downgrade.
 * These actions are never refused over the lock: when it cannot be had in time, or locks do
 * not work at all, they run anyway.
 */
function calagopus_BillingLock(array $params): bool
{
    $serviceId = (int) ($params['serviceid'] ?? 0);
    if ($serviceId < 1) {
        return false;
    }
    $locked = calagopus_SplitterLock($serviceId, 30);
    if (!$locked) {
        logModuleCall('calagopus', 'Service lock', ['serviceid' => $serviceId], 'not acquired within 30 s, continuing without it');
    }

    return $locked;
}

function calagopus_BillingUnlock(array $params, bool $locked): void
{
    if ($locked) {
        calagopus_SplitterUnlock((int) ($params['serviceid'] ?? 0));
    }
}

function calagopus_SplitterUnlock(int $serviceId): void
{
    try {
        Capsule::connection()->selectOne('SELECT RELEASE_LOCK(?) AS released', ['calagopus_splitter_' . $serviceId]);
    } catch (\Throwable $e) {
        // The lock ends with the database connection anyway.
    }
}

/**
 * Every save attempt, accepted or refused, goes to the WHMCS activity log, which records the
 * client and the address it came from. Only text written here is logged, never request data.
 */
function calagopus_SplitterAudit(int $serviceId, int $clientId, string $what): void
{
    if (function_exists('logActivity')) {
        try {
            logActivity('Calagopus server splitter - Service ID: ' . $serviceId . ' - ' . $what, $clientId);
        } catch (\Throwable $e) {
            // The activity log must never break a save.
        }
    }
}

/**
 * Validate and apply one save from the splitter page. Returns the JSON for the browser:
 * {ok, message, errors: [{row, field, message}], state}. Every message is written here or
 * in the Splitter class; panel responses and exception text are logged, never returned.
 */
function calagopus_SplitterHandleSave(array $params): array
{
    $fail = static fn (string $message): array => ['ok' => false, 'message' => $message, 'errors' => [], 'state' => null];

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        return $fail('Invalid request.');
    }

    $serviceId = (int) ($params['serviceid'] ?? 0);
    $ownerId = (int) ($params['userid'] ?? $params['clientsdetails']['userid'] ?? 0);
    $settings = Splitter::settings((string) ($params['serveraccesshash'] ?? ''));
    if (!calagopus_SplitterAllowed($params, $settings)) {
        calagopus_SplitterAudit($serviceId, $ownerId, 'save refused: not available to this session');

        return $fail('The server splitter is not available for this service.');
    }

    $token = $_POST['splitter_token'] ?? null;
    $known = $_SESSION['calagopus_splitter_csrf'] ?? null;
    if (!is_string($token) || !is_string($known) || !preg_match('/\A[0-9a-f]{64}\z/', $known) || !hash_equals($known, $token)) {
        calagopus_SplitterAudit($serviceId, $ownerId, 'save refused: missing or wrong form token');

        return $fail('Your session has expired. Reload the page and try again.');
    }

    $now = time();
    if ($now - (int) ($_SESSION['calagopus_splitter_last'] ?? 0) < 2) {
        return $fail('Please wait a moment before saving again.');
    }
    $_SESSION['calagopus_splitter_last'] = $now;

    // The payload is base64url, so it passes through WHMCS's input filtering unchanged.
    $payload = $_POST['payload'] ?? null;
    $json = is_string($payload) && preg_match('/\A[A-Za-z0-9_-]{1,40000}\z/', $payload)
        ? base64_decode(str_pad(strtr($payload, '-_', '+/'), strlen($payload) + (4 - strlen($payload) % 4) % 4, '='), true)
        : false;
    $input = $json === false ? null : json_decode($json, true, 6);
    if (!is_array($input)) {
        calagopus_SplitterAudit($serviceId, $ownerId, 'save refused: malformed request');

        return $fail('Invalid request.');
    }

    if (!calagopus_SplitterLock($serviceId)) {
        return $fail('Another change to this service is in progress. Try again in a moment.');
    }

    $changed = false;
    try {
        calagopus_SplitterBoot();
        $api = calagopus_API($params);
        $limits = calagopus_BuildLimits($params);

        $state = Splitter::load($api, (string) $serviceId, $limits, $settings);
        $plan = Splitter::plan($state, $settings, $input);
        if (isset($plan['errors'])) {
            // The page checks the same rules before it sends anything, so a refusal here means
            // the page was out of date or the request did not come from the page.
            calagopus_SplitterAudit($serviceId, $ownerId, 'save refused: ' . ($plan['stale'] ? 'page out of date' : 'did not pass validation'));

            return [
                'ok' => false,
                'message' => '',
                'errors' => $plan['errors'],
                'state' => $plan['stale'] ? calagopus_SplitterClientState($state, $settings, $params) : null,
            ];
        }

        $changed = true;
        $result = Splitter::apply($api, $state, $settings, $plan['ops'], [
            'limits' => $limits,
            'feature_limits' => calagopus_BuildFeatureLimits($params),
            'start_on_completion' => calagopus_OptionEnabled($params, 'start_on_completion'),
            'backup_configuration_uuid' => calagopus_GetOption($params, 'backup_configuration_uuid'),
        ]);

        if ($result['done']['primary'] > 0) {
            try {
                localAPI('UpdateClientProduct', [
                    'serviceid' => $serviceId,
                    'customfields' => base64_encode(serialize([
                        'Server UUID' => $result['primary'],
                        'Server ID' => substr($result['primary'], 0, 8),
                    ])),
                ]);
            } catch (\Exception $e) {
                // Non-fatal: the server is found by its external id.
            }
        }

        calagopus_SplitterAudit($serviceId, $ownerId, sprintf(
            'updated %d, deleted %d, created %d, primary changed: %s%s',
            $result['done']['update'],
            $result['done']['delete'],
            $result['done']['create'],
            $result['done']['primary'] ? 'yes' : 'no',
            $result['error'] === null ? '' : ' - stopped on an error'
        ));

        $fresh = Splitter::load($api, (string) $serviceId, $limits, $settings);

        return [
            'ok' => $result['error'] === null,
            'message' => $result['error'] ?? 'Saved.',
            'errors' => [],
            'state' => calagopus_SplitterClientState($fresh, $settings, $params),
        ];
    } catch (SplitterException $e) {
        return $fail($e->getMessage());
    } catch (\Throwable $e) {
        logModuleCall('calagopus', 'Splitter save', ['serviceid' => $serviceId], $e->getMessage(), $e->getTraceAsString());

        return $fail($changed
            ? 'Your changes were sent, but the result could not be read back. Reload the page to see the current state.'
            : 'The panel could not be reached. Nothing was changed.');
    } finally {
        calagopus_SplitterUnlock($serviceId);
    }
}
