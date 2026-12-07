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
 * JSON schema for a field type.
 *
 * @param array<string,mixed> $field Field definition.
 *
 * @return array<string,mixed>
 */
function restapi_openapi_field_schema(array $field): array {
	$schema = match ($field['type']) {
		'int'      => ['type' => ['integer', 'null']],
		'float'    => ['type' => ['number', 'null']],
		'bool'     => ['type' => ['boolean', 'null']],
		'datetime' => ['type' => ['string', 'null'], 'format' => 'date-time'],
		default    => ['type' => ['string', 'null']],
	};

	if ($field['description'] !== '') {
		$schema['description'] = $field['description'];
	}

	if (!empty($field['enum'])) {
		$schema['enum'] = array_merge($field['enum'], [null]);
	}

	return $schema;
}

/**
 * Plain schema type used for query parameters.
 *
 * @param string $type Field type.
 *
 * @return array<string,mixed>
 */
function restapi_openapi_param_schema(string $type): array {
	return match ($type) {
		'int'      => ['type' => 'integer'],
		'float'    => ['type' => 'number'],
		'bool'     => ['type' => 'boolean'],
		'datetime' => ['type' => 'string', 'format' => 'date-time'],
		default    => ['type' => 'string'],
	};
}

/**
 * Description of the operators a field accepts.
 *
 * @param string        $name Field name.
 * @param array<string> $ops  Operators.
 *
 * @return string
 */
function restapi_openapi_ops_text(string $name, array $ops): string {
	$labels = [
		'eq'   => 'equals',
		'ne'   => 'not equal',
		'in'   => 'any of a comma separated list',
		'like' => 'pattern, * is a wildcard',
		'gt'   => 'greater than',
		'gte'  => 'greater or equal',
		'lt'   => 'less than',
		'lte'  => 'less or equal',
	];

	$parts = [];

	foreach ($ops as $op) {
		$parts[] = '`filter[' . $name . '][' . $op . ']` ' . $labels[$op];
	}

	return implode('; ', $parts);
}

/**
 * Query parameters for a collection endpoint.
 *
 * @param array<string,mixed>               $res    Resource.
 * @param array<string,array<string,mixed>> $fields Visible fields.
 *
 * @return array<int,array<string,mixed>>
 */
function restapi_openapi_list_params(array $res, array $fields): array {
	$names    = array_keys($fields);
	$sortable = [];

	foreach ($fields as $name => $field) {
		if (!empty($field['sort'])) {
			$sortable[] = $name;
		}
	}

	$sizes  = restapi_page_size_limits();
	$params = [
		[
			'name'        => 'fields',
			'in'          => 'query',
			'description' => 'Comma separated fields to return, or * for all. Default: ' . implode(',', array_intersect($res['default_fields'], $names)),
			'schema'      => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => array_merge(['*'], $names)]],
			'style'       => 'form',
			'explode'     => false,
		],
		[
			'name'        => 'sort',
			'in'          => 'query',
			'description' => 'Comma separated sort fields, prefix with - for descending. Default: ' . $res['default_sort'],
			'schema'      => ['type' => 'string'],
			'example'     => '-' . ($sortable[0] ?? 'id'),
		],
		[
			'name'        => 'page',
			'in'          => 'query',
			'description' => 'Page number, starting at 1. Cannot be combined with offset or limit.',
			'schema'      => ['type' => 'integer', 'minimum' => 1, 'maximum' => RESTAPI_OFFSET_CEILING, 'default' => 1],
		],
		[
			'name'        => 'per_page',
			'in'          => 'query',
			'description' => 'Rows per page.',
			'schema'      => ['type' => 'integer', 'minimum' => 1, 'maximum' => $sizes['max'], 'default' => $sizes['default']],
		],
		[
			'name'        => 'offset',
			'in'          => 'query',
			'description' => 'Rows to skip before the first row returned, starting at 0. With limit, returns any row range: offset=200&limit=200 returns rows 201 to 400. Cannot be combined with page or per_page.',
			'schema'      => ['type' => 'integer', 'minimum' => 0, 'maximum' => RESTAPI_OFFSET_CEILING, 'default' => 0],
		],
		[
			'name'        => 'limit',
			'in'          => 'query',
			'description' => 'Rows to return from offset.',
			'schema'      => ['type' => 'integer', 'minimum' => 1, 'maximum' => $sizes['max'], 'default' => $sizes['default']],
		],
	];

	$searchable = array_keys(array_filter($fields, function (array $field): bool {
		return !empty($field['search']);
	}));

	if (cacti_sizeof($searchable)) {
		$params[] = [
			'name'        => 'search',
			'in'          => 'query',
			'description' => 'Case insensitive substring match across: ' . implode(', ', $searchable),
			'schema'      => ['type' => 'string', 'maxLength' => 128],
		];
	}

	// One deepObject parameter instead of one per column, so the interactive
	// documentation shows the Try button right below a handful of inputs.
	$filters = [];

	foreach ($fields as $name => $field) {
		if (cacti_sizeof($field['ops'])) {
			$filters[$name] = restapi_openapi_param_schema($field['type']) + ['description' => restapi_openapi_ops_text($name, $field['ops'])];
		}
	}

	if (cacti_sizeof($filters)) {
		$params[] = [
			'name'        => 'filter',
			'in'          => 'query',
			'description' => 'Filters on the listed fields: `filter[field]=value` for equality, or `filter[field][op]=value` with an operator (eq, ne, in, like, gt, gte, lt, lte). In the Try form, enter them as an object, e.g. {"' . array_key_first($filters) . '": "..."}.',
			'style'       => 'deepObject',
			'explode'     => true,
			'schema'      => ['type' => 'object', 'properties' => $filters],
			'example'     => new stdClass(),
		];
	}

	return $params;
}

/**
 * Time window parameters shared by the graph image and data endpoints.
 *
 * @param array<string,mixed> $id_param The path id parameter.
 *
 * @return array<int,array<string,mixed>>
 */
function restapi_openapi_time_params(array $id_param): array {
	$spans = [];

	foreach (restapi_timespans() as $span) {
		$spans[] = $span['slug'];
	}

	return [
		$id_param,
		['name' => 'timespan', 'in' => 'query', 'description' => 'A Cacti time span, as on the graph page time selector: name or id (see /timespans). Anchored at the last poller run like the graph pages unless anchor=now. Default: your Cacti default time span. Cannot be combined with start/end.', 'schema' => ['type' => 'string', 'enum' => $spans]],
		['name' => 'anchor', 'in' => 'query', 'description' => 'Reference time for timespan: poller (last poller run, like Cacti) or now.', 'schema' => ['type' => 'string', 'enum' => ['poller', 'now'], 'default' => 'poller']],
		['name' => 'start', 'in' => 'query', 'description' => 'Start: unix time, relative (-1d, -6h, -30m, -2w) or a date (2026-12-01, 2026-12-01T08:00:00Z).', 'schema' => ['type' => 'string']],
		['name' => 'end', 'in' => 'query', 'description' => 'End: unix time, now, relative or a date. Default now.', 'schema' => ['type' => 'string']],
		['name' => 'rra_id', 'in' => 'query', 'description' => 'Optional RRA (consolidation) id.', 'schema' => ['type' => 'integer']],
	];
}

/**
 * Build the OpenAPI 3.1 document for a user.
 *
 * @param int    $user_id User id.
 * @param string $scopes  Key scopes ('*' for the documentation page).
 *
 * @return array<string,mixed>
 */
function restapi_openapi_spec(int $user_id, string $scopes = '*'): array {
	$info = plugin_restapi_version();

	$spec = [
		'openapi' => '3.1.0',
		'info'    => [
			'title'       => 'Cacti REST API',
			'version'     => $info['version'] ?? '1.0',
			'description' => "Read-only REST API for Cacti. Only GET (and HEAD/OPTIONS) is supported.\n\n" .
				"Authenticate with `Authorization: Bearer <key>`. Create keys under Profile > API Keys.\n\n" .
				'Collections accept `fields`, `filter[field]` or `filter[field][op]`, `sort`, `search`, and either `page` and `per_page` or `offset` and `limit`. ' .
				'Only the endpoints and fields your account may see are listed here.',
			'license'     => ['name' => 'GPL-2.0-or-later', 'identifier' => 'GPL-2.0-or-later'],
		],
		'servers'    => [['url' => restapi_base_url()]],
		'security'   => [['bearerAuth' => []]],
		'tags'       => [],
		'paths'      => [],
		'components' => [
			'securitySchemes' => [
				'bearerAuth' => [
					'type'         => 'http',
					'scheme'       => 'bearer',
					'bearerFormat' => 'cacti_<prefix>_<secret>',
					'description'  => 'A Cacti API key from Profile > API Keys.',
				],
			],
			'schemas' => [
				'Problem' => [
					'type'       => 'object',
					'properties' => [
						'type'   => ['type' => 'string'],
						'title'  => ['type' => 'string'],
						'status' => ['type' => 'integer'],
						'detail' => ['type' => 'string'],
					],
				],
				'Meta' => [
					'type'       => 'object',
					'properties' => [
						'total'    => ['type' => 'integer'],
						'page'     => ['type' => 'integer'],
						'per_page' => ['type' => 'integer'],
						'pages'    => ['type' => 'integer'],
						'offset'   => ['type' => 'integer', 'description' => 'Rows skipped before the first row returned.'],
						'limit'    => ['type' => 'integer', 'description' => 'Rows requested, the same as per_page.'],
					],
				],
				'ExportColumn' => [
					'type'       => 'object',
					'properties' => [
						'name'                   => ['type' => 'string', 'description' => 'Column id used in columns= and in rows (col1, col2, ...).'],
						'legend'                 => ['type' => 'string', 'description' => 'Legend text, the CSV column header.'],
						'item_type'              => ['type' => 'string', 'description' => 'Graph item type (AREA, AREA:STACK, LINE1, ...).'],
						'stacked'                => ['type' => 'boolean'],
						'data_source'            => ['type' => 'string', 'description' => 'RRD data source name.'],
						'consolidation_function' => ['type' => 'string'],
						'cdef'                   => ['type' => ['string', 'null']],
						'graph_item_id'          => ['type' => 'integer'],
					],
				],
				'GraphExport' => [
					'type'       => 'object',
					'properties' => [
						'title'          => ['type' => 'string'],
						'vertical_label' => ['type' => 'string'],
						'start_date'     => ['type' => 'string', 'description' => 'Y-m-d H:i:s in the server time zone, as in the CSV.'],
						'end_date'       => ['type' => 'string'],
						'start'          => ['type' => 'integer'],
						'end'            => ['type' => 'integer'],
						'step'           => ['type' => 'integer'],
						'total_rows'     => ['type' => 'integer'],
						'expected_rows'  => ['type' => 'integer'],
						'missing_rows'   => ['type' => 'integer'],
						'graph_id'       => ['type' => 'integer'],
						'host_id'        => ['type' => 'integer'],
						'timezone'       => ['type' => 'string'],
						'timespan'       => ['type' => ['object', 'null'], 'description' => 'The Cacti time span used, null for an explicit start/end.'],
						'nth_percentile' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['value' => ['type' => 'string'], 'format' => ['type' => 'string']]]],
						'summation'      => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['value' => ['type' => 'string'], 'format' => ['type' => 'string']]]],
						'columns'        => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/ExportColumn']],
						'rows'           => ['type' => 'array', 'items' => ['type' => 'object', 'description' => 'date, timestamp and one member per selected column (number or null).']],
					],
				],
				'Links' => [
					'type'                 => 'object',
					'additionalProperties' => ['type' => 'string', 'format' => 'uri-reference'],
				],
			],
			'responses' => [
				'Error' => [
					'description' => 'Error',
					'content'     => ['application/problem+json' => ['schema' => ['$ref' => '#/components/schemas/Problem']]],
				],
				'TooManyRequests' => [
					'description' => 'Rate limit exceeded. See the Retry-After and RateLimit-* headers.',
					'content'     => ['application/problem+json' => ['schema' => ['$ref' => '#/components/schemas/Problem']]],
				],
			],
		],
	];

	$errors = [
		'400' => ['$ref' => '#/components/responses/Error'],
		'401' => ['$ref' => '#/components/responses/Error'],
		'404' => ['$ref' => '#/components/responses/Error'],
		'429' => ['$ref' => '#/components/responses/TooManyRequests'],
	];

	$spec['tags'][] = ['name' => 'Meta', 'description' => 'API information about the caller and the API itself.'];

	$meta_paths = [
		'/me'           => 'The authenticated user, key and rate limits.',
		'/version'      => 'Cacti, plugin and API versions.',
		'/health'       => 'API and poller health.',
		'/resources'    => 'Every resource and its columns (fields, types, filters).',
		'/openapi.json' => 'This document.',
		'/timespans'    => 'Cacti time spans usable as timespan= on graph data and images, with their current start and end.',
	];

	foreach ($meta_paths as $path => $summary) {
		$spec['paths'][$path] = [
			'get' => [
				'tags'      => ['Meta'],
				'summary'   => $summary,
				'responses' => array_merge(['200' => ['description' => 'OK', 'content' => ['application/json' => ['schema' => ['type' => 'object']]]]], $errors),
			],
		];
	}

	$resources = restapi_user_resources($user_id, $scopes);
	$tags      = [];

	foreach ($resources as $res) {
		$fields = restapi_resource_fields($res, $user_id);
		$schema = $res['schema'];
		$tag    = $res['plugin'] === '' ? $res['title'] : $res['tag'];

		if (!isset($tags[$tag])) {
			$tags[$tag] = ['name' => $tag];

			if ($res['plugin'] !== '') {
				$tags[$tag]['description']    = !empty($res['_builtin']) ? 'Data of the ' . $res['plugin'] . ' plugin (built-in support).' : 'Provided by the ' . $res['plugin'] . ' plugin.';
				$tags[$tag]['x-cacti-plugin'] = $res['plugin'];
			}
		}

		$props = [];

		foreach ($fields as $name => $field) {
			$props[$name] = restapi_openapi_field_schema($field);
		}

		$props['_links'] = ['$ref' => '#/components/schemas/Links'];

		$spec['components']['schemas'][$schema] = [
			'type'                 => 'object',
			'description'          => $res['description'],
			'properties'           => $props,
			'additionalProperties' => false,
		];

		$spec['components']['schemas'][$schema . 'List'] = [
			'type'       => 'object',
			'properties' => [
				'data'  => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/' . $schema]],
				'meta'  => ['$ref' => '#/components/schemas/Meta'],
				'links' => ['$ref' => '#/components/schemas/Links'],
			],
		];

		$list = [
			'get' => [
				'tags'        => [$tag],
				'summary'     => 'List ' . $res['title'],
				'description' => $res['description'],
				'operationId' => 'list' . str_replace('.', '', $schema),
				'parameters'  => restapi_openapi_list_params($res, $fields),
				'responses'   => array_merge(['200' => ['description' => 'OK', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/' . $schema . 'List']]]]], $errors),
			],
		];

		if ($res['plugin'] !== '') {
			$list['get']['x-cacti-plugin'] = $res['plugin'];
		}

		$spec['paths']['/' . $res['path']] = $list;

		if (!$res['item']) {
			continue;
		}

		$id_param = ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']];

		$spec['paths']['/' . $res['path'] . '/{id}'] = [
			'get' => [
				'tags'        => [$tag],
				'summary'     => 'Get one ' . $res['title'],
				'operationId' => 'get' . str_replace('.', '', $schema),
				'parameters'  => [$id_param, $list['get']['parameters'][0]],
				'responses'   => array_merge(['200' => ['description' => 'OK', 'content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => ['data' => ['$ref' => '#/components/schemas/' . $schema]]]]]]], $errors),
			],
		];

		foreach ($res['children'] as $child => $rel) {
			$child_res = restapi_resource($rel['resource'], $res['plugin']);

			if ($child_res === null || !isset($resources[$child_res['path']])) {
				continue;
			}

			$child_fields = restapi_resource_fields($child_res, $user_id);

			$spec['paths']['/' . $res['path'] . '/{id}/' . $child] = [
				'get' => [
					'tags'        => [$tag],
					'summary'     => $child_res['title'] . ' of one ' . $res['title'],
					'operationId' => 'list' . str_replace('.', '', $schema) . str_replace(' ', '', ucwords(str_replace('-', ' ', $child))),
					'parameters'  => array_merge([$id_param], restapi_openapi_list_params($child_res, $child_fields)),
					'responses'   => array_merge(['200' => ['description' => 'OK', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/' . $child_res['schema'] . 'List']]]]], $errors),
				],
			];
		}

		if ($res['path'] === 'graphs') {
			$time_params = restapi_openapi_time_params($id_param);

			$spec['paths']['/graphs/{id}/image'] = [
				'get' => [
					'tags'        => [$tag],
					'summary'     => 'Rendered graph image',
					'operationId' => 'getGraphImage',
					'parameters'  => array_merge($time_params, [
						['name' => 'format', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => ['png', 'svg'], 'default' => 'png']],
						['name' => 'width', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 50, 'maximum' => 3000]],
						['name' => 'height', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 30, 'maximum' => 3000]],
						['name' => 'legend', 'in' => 'query', 'schema' => ['type' => 'boolean', 'default' => true]],
					]),
					'responses'   => array_merge([
						'200' => ['description' => 'Image', 'content' => ['image/png' => ['schema' => ['type' => 'string', 'format' => 'binary']], 'image/svg+xml' => ['schema' => ['type' => 'string']]]],
					], $errors),
				],
			];

			$spec['paths']['/graphs/{id}/data'] = [
				'get' => [
					'tags'        => [$tag],
					'summary'     => 'Graph data export (same content as Cacti\'s graph export)',
					'description' => "Exports the data behind the graph for a time range or a Cacti time span. The summary members match the CSV from Cacti's graph export (Title, Vertical Label, Start/End Date, Step, Total/Expected/Missing Rows, Graph ID, Host ID, Nth Percentile, Summation). Columns are named col1, col2, ... in graph item order; list them with /graphs/{id}/columns or, for every graph of a template, /graph-templates/{id}/columns. Unknown values (NaN) are null.",
					'operationId' => 'getGraphData',
					'parameters'  => array_merge($time_params, [
						['name' => 'columns', 'in' => 'query', 'description' => 'Comma separated export columns to return, for example col1,col3. Default: all.', 'schema' => ['type' => 'string'], 'example' => 'col1,col2'],
						['name' => 'format', 'in' => 'query', 'description' => 'json, or csv for the same layout as Cacti\'s graph export.', 'schema' => ['type' => 'string', 'enum' => ['json', 'csv'], 'default' => 'json']],
					]),
					'responses'   => array_merge([
						'200' => ['description' => 'Export', 'content' => [
							'application/json' => ['schema' => ['type' => 'object', 'properties' => ['data' => ['$ref' => '#/components/schemas/GraphExport']]]],
							'text/csv'         => ['schema' => ['type' => 'string']],
						]],
					], $errors),
				],
			];

			$spec['paths']['/graphs/{id}/columns'] = [
				'get' => [
					'tags'        => [$tag],
					'summary'     => 'Export columns of one graph',
					'operationId' => 'getGraphColumns',
					'parameters'  => [$id_param],
					'responses'   => array_merge(['200' => ['description' => 'Columns', 'content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => [
						'graph_id' => ['type' => 'integer'],
						'columns'  => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/ExportColumn']],
					]]]]]], $errors),
				],
			];
		}

		if ($res['path'] === 'graph-templates') {
			$spec['paths']['/graph-templates/{id}/columns'] = [
				'get' => [
					'tags'        => [$tag],
					'summary'     => 'Export columns every graph of this template returns from /graphs/{id}/data',
					'operationId' => 'getGraphTemplateColumns',
					'parameters'  => [$id_param],
					'responses'   => array_merge(['200' => ['description' => 'Columns', 'content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => [
						'graph_template_id' => ['type' => 'integer'],
						'note'              => ['type' => 'string'],
						'columns'           => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/ExportColumn']],
					]]]]]], $errors),
				],
			];
		}
	}

	$spec['tags'] = array_merge($spec['tags'], array_values($tags));

	return $spec;
}

/**
 * Column reference for every resource the user can see, used by
 * /v1/resources and the Column Reference help page.
 *
 * @param int    $user_id User id.
 * @param string $scopes  Key scopes.
 *
 * @return array<int,array<string,mixed>>
 */
function restapi_column_reference(int $user_id, string $scopes = '*'): array {
	$out = [];

	foreach (restapi_user_resources($user_id, $scopes) as $res) {
		$fields = [];

		foreach (restapi_resource_fields($res, $user_id) as $name => $field) {
			$fields[] = [
				'name'        => $name,
				'type'        => $field['type'],
				'description' => $field['description'],
				'default'     => in_array($name, $res['default_fields'], true),
				'filters'     => $field['ops'],
				'sortable'    => (bool) $field['sort'],
				'searchable'  => (bool) $field['search'],
				'enum'        => $field['enum'] ?? null,
				'link'        => $field['link'] ?? null,
			];
		}

		$out[] = [
			'name'         => $res['name'],
			'path'         => '/' . $res['path'],
			'title'        => $res['title'],
			'plugin'       => $res['plugin'] === '' ? null : $res['plugin'],
			'builtin'      => !empty($res['_builtin']),
			'item'         => (bool) $res['item'],
			'description'  => $res['description'],
			'scope'        => $res['scope'],
			'cost'         => $res['cost'],
			'default_sort' => $res['default_sort'],
			'children'     => array_keys($res['children']),
			'fields'       => $fields,
		];
	}

	return $out;
}
