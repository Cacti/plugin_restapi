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

/**
 * Table definitions owned by the plugin, consumed by
 * api_plugin_db_table_create() and db_update_table().
 *
 * @return array<string,array<string,mixed>>
 */
function restapi_table_definitions(): array {
	$tables = [];

	$data                  = [];
	$data['columns'][]     = ['name' => 'id',             'type' => 'int(10)',       'unsigned' => true, 'NULL' => false, 'auto_increment' => true];
	$data['columns'][]     = ['name' => 'user_id',        'type' => 'int(10)',       'unsigned' => true, 'NULL' => false, 'default' => 0];
	$data['columns'][]     = ['name' => 'name',           'type' => 'varchar(64)',   'NULL' => false, 'default' => ''];
	$data['columns'][]     = ['name' => 'prefix',         'type' => 'char(8)',       'NULL' => false, 'default' => ''];
	$data['columns'][]     = ['name' => 'secret_hash',    'type' => 'char(64)',      'NULL' => false, 'default' => ''];
	$data['columns'][]     = ['name' => 'pepper_id',      'type' => 'smallint(5)',   'unsigned' => true, 'NULL' => false, 'default' => 1];
	$data['columns'][]     = ['name' => 'scopes',         'type' => 'varchar(' . RESTAPI_SCOPES_MAX . ')', 'NULL' => false, 'default' => '*'];
	$data['columns'][]     = ['name' => 'allowed_cidrs',  'type' => 'varchar(' . (RESTAPI_CIDRS_MAX + 1) . ')', 'NULL' => false, 'default' => ''];
	$data['columns'][]     = ['name' => 'created',        'type' => 'timestamp',     'NULL' => false, 'default' => 'CURRENT_TIMESTAMP'];
	$data['columns'][]     = ['name' => 'created_by',     'type' => 'int(10)',       'unsigned' => true, 'NULL' => false, 'default' => 0];
	$data['columns'][]     = ['name' => 'created_by_key', 'type' => 'int(10)',       'unsigned' => true, 'NULL' => false, 'default' => 0];
	$data['columns'][]     = ['name' => 'expires',        'type' => 'datetime',      'NULL' => true];
	$data['columns'][]     = ['name' => 'last_used',      'type' => 'datetime',      'NULL' => true];
	$data['columns'][]     = ['name' => 'last_ip',        'type' => 'varchar(45)',   'NULL' => false, 'default' => ''];
	$data['columns'][]     = ['name' => 'last_path',      'type' => 'varchar(255)',  'NULL' => false, 'default' => ''];
	$data['columns'][]     = ['name' => 'use_count',      'type' => 'bigint(20)',    'unsigned' => true, 'NULL' => false, 'default' => 0];
	$data['columns'][]     = ['name' => 'rotated_from',   'type' => 'int(10)',       'unsigned' => true, 'NULL' => false, 'default' => 0];
	$data['columns'][]     = ['name' => 'rotated_to',     'type' => 'int(10)',       'unsigned' => true, 'NULL' => false, 'default' => 0];
	$data['columns'][]     = ['name' => 'grace_until',    'type' => 'datetime',      'NULL' => true];
	$data['columns'][]     = ['name' => 'reminded',       'type' => 'tinyint(3)',    'unsigned' => true, 'NULL' => false, 'default' => 0];
	$data['columns'][]     = ['name' => 'revoked',        'type' => 'char(2)',       'NULL' => false, 'default' => ''];
	$data['columns'][]     = ['name' => 'revoked_at',     'type' => 'datetime',      'NULL' => true];
	$data['columns'][]     = ['name' => 'revoked_by',     'type' => 'int(10)',       'unsigned' => true, 'NULL' => false, 'default' => 0];
	$data['columns'][]     = ['name' => 'revoked_reason', 'type' => 'varchar(255)',  'NULL' => false, 'default' => ''];
	$data['primary']       = ['id'];
	$data['unique_keys'][] = ['name' => 'prefix', 'columns' => ['prefix']];
	$data['keys'][]        = ['name' => 'user_id', 'columns' => ['user_id']];
	$data['keys'][]        = ['name' => 'created_by_key', 'columns' => ['created_by_key']];
	$data['type']          = 'InnoDB';
	$data['comment']       = 'REST API keys (secrets stored as HMAC only)';

	$tables['plugin_restapi_keys'] = $data;

	$data              = [];
	$data['columns'][] = ['name' => 'user_id',    'type' => 'int(10)',   'unsigned' => true, 'NULL' => false];
	$data['columns'][] = ['name' => 'rpm',        'type' => 'int(10)',   'unsigned' => true, 'NULL' => false, 'default' => 0];
	$data['columns'][] = ['name' => 'burst',      'type' => 'int(10)',   'unsigned' => true, 'NULL' => false, 'default' => 0];
	$data['columns'][] = ['name' => 'blocked',    'type' => 'char(2)',   'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'notes',      'type' => 'varchar(255)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'updated',    'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP'];
	$data['columns'][] = ['name' => 'updated_by', 'type' => 'int(10)',   'unsigned' => true, 'NULL' => false, 'default' => 0];
	$data['primary']   = ['user_id'];
	$data['type']      = 'InnoDB';
	$data['comment']   = 'REST API per user rate limit overrides';

	$tables['plugin_restapi_user_limits'] = $data;

	$data              = [];
	$data['columns'][] = ['name' => 'scope',   'type' => 'varchar(64)',   'NULL' => false];
	$data['columns'][] = ['name' => 'tokens',  'type' => 'double',        'NULL' => false, 'default' => 0];
	$data['columns'][] = ['name' => 'updated', 'type' => 'double',        'NULL' => false, 'default' => 0];
	$data['primary']   = ['scope'];
	$data['type']      = 'InnoDB';
	$data['comment']   = 'REST API token buckets (system, user, failed auth per IP)';

	$tables['plugin_restapi_buckets'] = $data;

	$data              = [];
	$data['columns'][] = ['name' => 'ts_minute', 'type' => 'datetime',    'NULL' => false];
	$data['columns'][] = ['name' => 'key_id',    'type' => 'int(10)',     'unsigned' => true, 'NULL' => false, 'default' => 0];
	$data['columns'][] = ['name' => 'user_id',   'type' => 'int(10)',     'unsigned' => true, 'NULL' => false, 'default' => 0];
	$data['columns'][] = ['name' => 'resource',  'type' => 'varchar(96)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'ip',        'type' => 'varchar(45)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'requests',  'type' => 'int(10)',     'unsigned' => true, 'NULL' => false, 'default' => 0];
	$data['columns'][] = ['name' => 'throttled', 'type' => 'int(10)',     'unsigned' => true, 'NULL' => false, 'default' => 0];
	$data['columns'][] = ['name' => 'errors',    'type' => 'int(10)',     'unsigned' => true, 'NULL' => false, 'default' => 0];
	$data['columns'][] = ['name' => 'bytes',     'type' => 'bigint(20)',  'unsigned' => true, 'NULL' => false, 'default' => 0];
	$data['columns'][] = ['name' => 'msecs',     'type' => 'bigint(20)',  'unsigned' => true, 'NULL' => false, 'default' => 0];
	$data['primary']   = ['ts_minute', 'key_id', 'resource', 'ip'];
	$data['keys'][]    = ['name' => 'user_ts', 'columns' => ['user_id', 'ts_minute']];
	$data['type']      = 'InnoDB';
	$data['comment']   = 'REST API usage aggregated per minute';

	$tables['plugin_restapi_usage'] = $data;

	$data              = [];
	$data['columns'][] = ['name' => 'plugin',      'type' => 'varchar(64)',  'NULL' => false];
	$data['columns'][] = ['name' => 'resource',    'type' => 'varchar(64)',  'NULL' => false];
	$data['columns'][] = ['name' => 'fingerprint', 'type' => 'char(64)',     'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'approved',    'type' => 'char(2)',      'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'approved_fp', 'type' => 'char(64)',     'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'approved_by', 'type' => 'int(10)',      'unsigned' => true, 'NULL' => false, 'default' => 0];
	$data['columns'][] = ['name' => 'approved_at', 'type' => 'datetime',     'NULL' => true];
	$data['columns'][] = ['name' => 'last_error',  'type' => 'varchar(512)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'first_seen',  'type' => 'timestamp',    'NULL' => false, 'default' => 'CURRENT_TIMESTAMP'];
	$data['primary']   = ['plugin', 'resource'];
	$data['type']      = 'InnoDB';
	$data['comment']   = 'REST API plugin resource approvals';

	$tables['plugin_restapi_plugin_resources'] = $data;

	$data              = [];
	$data['columns'][] = ['name' => 'id',               'type' => 'int(10)',      'unsigned' => true, 'NULL' => false, 'auto_increment' => true];
	$data['columns'][] = ['name' => 'user_id',          'type' => 'int(10)',      'unsigned' => true, 'NULL' => false, 'default' => 0];
	$data['columns'][] = ['name' => 'key_id',           'type' => 'int(10)',      'unsigned' => true, 'NULL' => false, 'default' => 0];
	$data['columns'][] = ['name' => 'verb',             'type' => 'varchar(64)',  'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'target',           'type' => 'varchar(255)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'params',           'type' => 'text',         'NULL' => true];
	$data['columns'][] = ['name' => 'state',            'type' => 'varchar(16)',  'NULL' => false, 'default' => 'queued'];
	$data['columns'][] = ['name' => 'progress',         'type' => 'tinyint(3)',   'unsigned' => true, 'NULL' => false, 'default' => 0];
	$data['columns'][] = ['name' => 'cancel_requested', 'type' => 'char(2)',      'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'result',           'type' => 'mediumtext',   'NULL' => true];
	$data['columns'][] = ['name' => 'error',            'type' => 'text',         'NULL' => true];
	$data['columns'][] = ['name' => 'created',          'type' => 'datetime',     'NULL' => false];
	$data['columns'][] = ['name' => 'started',          'type' => 'datetime',     'NULL' => true];
	$data['columns'][] = ['name' => 'ended',            'type' => 'datetime',     'NULL' => true];
	$data['primary']   = ['id'];
	$data['keys'][]    = ['name' => 'user_id', 'columns' => ['user_id']];
	$data['keys'][]    = ['name' => 'state', 'columns' => ['state']];
	$data['type']      = 'InnoDB';
	$data['comment']   = 'REST API long-running operations (AIP-151)';

	$tables['plugin_restapi_operations'] = $data;

	$data              = [];
	$data['columns'][] = ['name' => 'key_id',      'type' => 'int(10)',      'unsigned' => true, 'NULL' => false];
	$data['columns'][] = ['name' => 'request_id',  'type' => 'varchar(128)', 'NULL' => false];
	$data['columns'][] = ['name' => 'fingerprint', 'type' => 'char(64)',     'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'status',      'type' => 'smallint(5)',  'unsigned' => true, 'NULL' => false, 'default' => 0];
	$data['columns'][] = ['name' => 'response',    'type' => 'mediumtext',   'NULL' => true];
	$data['columns'][] = ['name' => 'created',     'type' => 'datetime',     'NULL' => false];
	$data['primary']   = ['key_id', 'request_id'];
	$data['keys'][]    = ['name' => 'created', 'columns' => ['created']];
	$data['type']      = 'InnoDB';
	$data['comment']   = 'REST API write requests by retry key (Idempotency-Key, AIP-155)';

	$tables['plugin_restapi_requests'] = $data;

	$data              = [];
	$data['columns'][] = ['name' => 'name',    'type' => 'varchar(191)', 'NULL' => false];
	$data['columns'][] = ['name' => 'token',   'type' => 'char(32)',     'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'expires', 'type' => 'datetime',     'NULL' => false];
	$data['primary']   = ['name'];
	$data['keys'][]    = ['name' => 'expires', 'columns' => ['expires']];
	$data['type']      = 'InnoDB';
	$data['comment']   = 'REST API write locks: one change at a time per object, so update guards hold';

	$tables['plugin_restapi_locks'] = $data;

	return $tables;
}

/**
 * Create or reconcile every plugin table.
 *
 * @return bool True when every table exists afterwards.
 */
function restapi_setup_tables(): bool {
	$ok = true;

	foreach (restapi_table_definitions() as $table => $data) {
		if (db_table_exists($table)) {
			if (db_update_table($table, $data) === false) {
				cacti_log(sprintf('ERROR: RESTAPI could not reconcile table %s', $table), false, 'RESTAPI');

				$ok = false;
			}
		} else {
			api_plugin_db_table_create('restapi', $table, $data);

			// Re-check with $log off: the same call as above would be treated as unchanged.
			if (!db_table_exists($table, false)) {
				$ok = false;
			}
		}
	}

	return $ok;
}
