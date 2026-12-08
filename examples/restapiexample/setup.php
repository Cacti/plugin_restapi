<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Reference plugin showing how any Cacti plugin publishes read-only data
 * through the REST API plugin without changing it. See
 * docs/PLUGIN_DEVELOPERS.md in plugin_restapi for the full contract.
 *
 * Install by copying (or linking) this directory to plugins/restapiexample.
 */

/**
 * @return void
 */
function plugin_restapiexample_install(): void {
	// the only line a plugin needs to take part in the REST API
	api_plugin_register_hook('restapiexample', 'restapi_resources', 'restapiexample_restapi_resources', 'setup.php');

	// the realm that guards the data, in the UI and in the API alike
	api_plugin_register_realm('restapiexample', 'restapiexample.php', __('View REST API Example Sensors', 'restapiexample'), 1);

	$data              = [];
	$data['columns'][] = ['name' => 'id',          'type' => 'int(10)',      'unsigned' => true, 'NULL' => false, 'auto_increment' => true];
	$data['columns'][] = ['name' => 'host_id',     'type' => 'int(10)',      'unsigned' => true, 'NULL' => false, 'default' => 0];
	$data['columns'][] = ['name' => 'name',        'type' => 'varchar(64)',  'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'temperature', 'type' => 'double',       'NULL' => true];
	$data['columns'][] = ['name' => 'status',      'type' => 'varchar(16)',  'NULL' => false, 'default' => 'ok'];
	$data['columns'][] = ['name' => 'api_token',   'type' => 'varchar(64)',  'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'updated',     'type' => 'timestamp',    'NULL' => false, 'default' => 'CURRENT_TIMESTAMP'];
	$data['primary']   = ['id'];
	$data['keys'][]    = ['name' => 'host_id', 'columns' => ['host_id']];
	$data['type']      = 'InnoDB';
	$data['comment']   = 'Example sensors published through the REST API';

	api_plugin_db_table_create('restapiexample', 'restapiexample_sensors', $data);

	if (!db_fetch_cell('SELECT COUNT(*) FROM restapiexample_sensors')) {
		$hosts = array_column(db_fetch_assoc('SELECT id FROM host ORDER BY id LIMIT 3'), 'id');

		foreach ($hosts as $i => $host_id) {
			db_execute_prepared('INSERT INTO restapiexample_sensors
				(host_id, name, temperature, status, api_token)
				VALUES (?, ?, ?, ?, ?)',
				[$host_id, 'Inlet ' . ($i + 1), 21.5 + $i * 3.25, $i === 2 ? 'warning' : 'ok', bin2hex(random_bytes(16))]);
		}
	}
}

/**
 * @return bool
 */
function plugin_restapiexample_uninstall(): bool {
	return true;
}

/**
 * @return bool
 */
function plugin_restapiexample_check_config(): bool {
	return true;
}

/**
 * @return array<string,string>
 */
function plugin_restapiexample_version(): array {
	$info = parse_ini_file(__DIR__ . '/INFO', true);

	return (is_array($info) && isset($info['info'])) ? $info['info'] : [];
}

/**
 * restapi_resources hook. Returns the resources this plugin publishes. The
 * api_token column exists in the table but is deliberately not listed, so it
 * can never be returned; listing it would be rejected anyway because the
 * name matches the sensitive pattern.
 *
 * @param array<string,mixed> $data Descriptors from other plugins.
 *
 * @return array<string,mixed>
 */
function restapiexample_restapi_resources(array $data): array {
	$data['restapiexample'] = [
		'contract'  => 1,
		'tag'       => 'Example Sensors',
		'realm'     => 'restapiexample.php',
		'resources' => [
			'sensors' => [
				'title'       => 'Sensors',
				'description' => 'Temperature sensors attached to devices.',
				'from'        => 'restapiexample_sensors AS s
					LEFT JOIN host AS h
					ON h.id = s.host_id',
				'id'          => 's.id',
				'acl'         => ['device' => 's.host_id'],
				'fields'      => [
					'id'          => ['sql' => 's.id',          'type' => 'int',      'description' => 'Sensor id.'],
					'name'        => ['sql' => 's.name',        'type' => 'string',   'description' => 'Sensor name.', 'search' => true],
					'host_id'     => ['sql' => 's.host_id',     'type' => 'int',      'description' => 'Device id.', 'link' => 'devices'],
					'device'      => ['sql' => 'h.description', 'type' => 'string',   'description' => 'Device description.'],
					'temperature' => ['sql' => 's.temperature', 'type' => 'float',    'description' => 'Last reading in degrees Celsius.'],
					'status'      => ['sql' => 's.status',      'type' => 'string',   'description' => 'ok, warning or critical.', 'enum' => ['ok', 'warning', 'critical'], 'ops' => ['eq', 'in']],
					'updated'     => ['sql' => 's.updated',     'type' => 'datetime', 'description' => 'Time of the last reading.'],
				],
				'default_fields' => ['id', 'name', 'host_id', 'temperature', 'status'],
				'default_sort'   => 'name',
			],
			'summary' => [
				'title'       => 'Sensor Summary',
				'description' => 'Per device rollup computed by a handler function.',
				'handler'     => 'restapiexample_summary',
				'cost'        => 2,
				'fields'      => [
					'id'       => ['type' => 'int',   'description' => 'Device id.'],
					'device'   => ['type' => 'string', 'description' => 'Device description.', 'search' => true],
					'sensors'  => ['type' => 'int',   'description' => 'Number of sensors.'],
					'max_temp' => ['type' => 'float', 'description' => 'Highest reading.'],
					'warnings' => ['type' => 'int',   'description' => 'Sensors not ok.'],
				],
				'default_sort' => '-max_temp',
			],
		],
	];

	return $data;
}

/**
 * Handler for the summary resource. The context provides the caller's
 * permission SQL; restapi then applies read_mask, filter, order_by and paging to
 * the rows returned here.
 *
 * @param RestApiContext $ctx Request context.
 *
 * @return array<int,array<string,mixed>>
 */
function restapiexample_summary(RestApiContext $ctx): array {
	return db_fetch_assoc_prepared('SELECT s.host_id AS id, h.description AS device,
		COUNT(*) AS sensors,
		MAX(s.temperature) AS max_temp,
		SUM(s.status != "ok") AS warnings
		FROM restapiexample_sensors AS s
		INNER JOIN host AS h
		ON h.id = s.host_id
		WHERE ' . $ctx->aclWhere('s.host_id') . '
		GROUP BY s.host_id, h.description',
		$ctx->aclParams());
}
