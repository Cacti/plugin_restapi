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
 * Built-in resources for the alarmmanager plugin. Callers see the alarms of
 * the devices they may see; Alarm Manager administrators see all. Event
 * payloads and ingestion tokens are never published.
 *
 * @return array<string,mixed>
 */
function restapi_builtin_alarmmanager(): array {
	$realm = ['alarmmanager.php'];

	$r = [];

	$r['events'] = [
		'title'        => 'Alarm Events',
		'description'  => 'Alarm transitions received by the Alarm Manager (metadata; payloads are not published).',
		'realm'        => $realm,
		'from'         => 'plugin_alarmmanager_events AS e',
		'id'           => 'e.id',
		'acl_callback' => 'restapi_builtin_alarmmanager_events_acl',
		'cost'         => 2,
		'fields'       => [
			'id'                   => ['sql' => 'e.id',                   'type' => 'int',      'description' => 'Event id.'],
			'event_id'             => ['sql' => 'e.event_id',             'type' => 'string',   'description' => 'Producer event id.'],
			'source'               => ['sql' => 'e.source',               'type' => 'string',   'description' => 'Producer (thold, syslog, monitor, ...).'],
			'source_instance'      => ['sql' => 'e.source_instance',      'type' => 'string',   'description' => 'Producer instance.'],
			'resource_id'          => ['sql' => 'e.resource_id',          'type' => 'string',   'description' => 'Resource the alarm is about.', 'search' => true],
			'alarm_key'            => ['sql' => 'e.alarm_key',            'type' => 'string',   'description' => 'Alarm key.', 'search' => true],
			'episode_id'           => ['sql' => 'e.episode_id',           'type' => 'string',   'description' => 'Episode the event belongs to.'],
			'sequence'             => ['sql' => 'e.sequence',             'type' => 'int',      'description' => 'Sequence within the alarm stream.'],
			'transition'           => ['sql' => 'e.transition',           'type' => 'string',   'description' => 'Transition (raise, update, clear, ...).'],
			'severity'             => ['sql' => 'e.severity',             'type' => 'string',   'description' => 'Severity.'],
			'occurred_at'          => ['sql' => 'e.occurred_at',          'type' => 'datetime', 'description' => 'Time at the producer.'],
			'received_at'          => ['sql' => 'e.received_at',          'type' => 'datetime', 'description' => 'Time received.'],
			'collector_id'         => ['sql' => 'e.collector_id',         'type' => 'int',      'description' => 'Data collector that produced the event.', 'link' => 'pollers'],
			'processing_poller_id' => ['sql' => 'e.processing_poller_id', 'type' => 'int',      'description' => 'Data collector that processed the event.', 'link' => 'pollers'],
			'mode'                 => ['sql' => 'e.mode',                 'type' => 'string',   'description' => 'Delivery mode.'],
		],
		'default_fields' => ['id', 'source', 'resource_id', 'alarm_key', 'transition', 'severity', 'occurred_at'],
		'default_sort'   => '-id',
	];

	$r['states'] = [
		'title'        => 'Alarm States',
		'description'  => 'Current state of each alarm stream. Use filter=active=true for open alarms.',
		'realm'        => $realm,
		'item'         => false,
		'from'         => 'plugin_alarmmanager_states AS s',
		'id'           => 's.stream_key',
		'acl_callback' => 'restapi_builtin_alarmmanager_states_acl',
		'fields'       => [
			'stream_key'    => ['sql' => 's.stream_key',    'type' => 'string',   'description' => 'Alarm stream key.'],
			'episode_id'    => ['sql' => 's.episode_id',    'type' => 'string',   'description' => 'Current episode.'],
			'active'        => ['sql' => 's.active = 1',    'type' => 'bool',     'description' => 'True while the alarm is open.'],
			'acknowledged'  => ['sql' => 's.acknowledged = 1', 'type' => 'bool',  'description' => 'True when acknowledged.'],
			'severity'      => ['sql' => 's.severity',      'type' => 'string',   'description' => 'Severity.'],
			'summary'       => ['sql' => 's.summary',       'type' => 'string',   'description' => 'Summary.', 'search' => true],
			'last_sequence' => ['sql' => 's.last_sequence', 'type' => 'int',      'description' => 'Last sequence applied.'],
			'last_event_id' => ['sql' => 's.last_event_id', 'type' => 'int',      'description' => 'Last event id.', 'link' => 'plugins/alarmmanager/events'],
			'updated_at'    => ['sql' => 's.updated_at',    'type' => 'datetime', 'description' => 'Last change.'],
		],
		'default_sort' => '-updated_at',
	];

	$r['episodes'] = [
		'title'        => 'Alarm Episodes',
		'description'  => 'Alarm episodes from raise to clear.',
		'realm'        => $realm,
		'item'         => false,
		'from'         => 'plugin_alarmmanager_episodes AS ep',
		'id'           => 'ep.stream_key',
		'acl_callback' => 'restapi_builtin_alarmmanager_episodes_acl',
		'key'          => ['ep.episode_id'],
		'fields'       => [
			'stream_key' => ['sql' => 'ep.stream_key', 'type' => 'string',   'description' => 'Alarm stream key.'],
			'episode_id' => ['sql' => 'ep.episode_id', 'type' => 'string',   'description' => 'Episode id.'],
			'status'     => ['sql' => 'ep.status',     'type' => 'string',   'description' => 'Status.'],
			'raised_at'  => ['sql' => 'ep.raised_at',  'type' => 'datetime', 'description' => 'Raised.'],
			'ended_at'   => ['sql' => 'ep.ended_at',   'type' => 'datetime', 'description' => 'Cleared (null while open).'],
		],
		'default_sort' => '-raised_at',
	];

	return [
		'tag'       => 'Alarm Manager',
		'resources' => $r,
	];
}

/**
 * Condition on the events (alias e) a caller may see, as Alarm Manager's own
 * page applies it: every event for its administrators, and for others those
 * of the devices they may see. An event without a device is for
 * administrators only.
 *
 * @param int $user_id Caller.
 *
 * @return string SQL condition, '' when the caller may see every event.
 */
function restapi_builtin_alarmmanager_device_rule(int $user_id): string {
	$admin = (int) get_guest_account() !== $user_id
		&& restapi_int(read_config_option('auth_method')) > 0
		&& is_realm_allowed(1, $user_id)
		&& restapi_user_has_realm($user_id, ['alarmmanager_admin.php']);

	return $admin ? '' : 'e.device_id IN (' . restapi_acl_device_sql($user_id) . ')';
}

/**
 * Events the caller may see.
 *
 * @param int $user_id Caller.
 *
 * @return string SQL condition.
 */
function restapi_builtin_alarmmanager_events_acl(int $user_id): string {
	$rule = restapi_builtin_alarmmanager_device_rule($user_id);

	return $rule === '' ? '1 = 1' : $rule;
}

/**
 * States the caller may see, through the last event of each: that is how
 * Alarm Manager finds the device of an active condition.
 *
 * @param int $user_id Caller.
 *
 * @return string SQL condition.
 */
function restapi_builtin_alarmmanager_states_acl(int $user_id): string {
	$rule = restapi_builtin_alarmmanager_device_rule($user_id);

	return $rule === '' ? '1 = 1' : 'EXISTS (SELECT 1
		FROM plugin_alarmmanager_events AS e
		WHERE e.id = s.last_event_id
		AND ' . $rule . ')';
}

/**
 * Episodes the caller may see, through the events that belong to each. The
 * devices are read first: with the query for them inside the condition, the
 * database runs it once for every episode.
 *
 * @param int $user_id Caller.
 *
 * @return string SQL condition.
 */
function restapi_builtin_alarmmanager_episodes_acl(int $user_id): string {
	if (restapi_builtin_alarmmanager_device_rule($user_id) === '') {
		return '1 = 1';
	}

	$devices = array_map(restapi_int(...), array_column(restapi_rows(db_fetch_assoc(restapi_acl_device_sql($user_id))), 'id'));

	return $devices === [] ? '1 = 0' : 'EXISTS (SELECT 1
		FROM plugin_alarmmanager_events AS e
		WHERE e.stream_key = ep.stream_key
		AND e.episode_id = ep.episode_id
		AND e.device_id IN (' . implode(',', $devices) . '))';
}
