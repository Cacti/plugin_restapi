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
 * Query parameters accepted on collection requests.
 *
 * @return array<string>
 */
function restapi_list_params(): array {
	return ['fields', 'filter', 'sort', 'search', 'page', 'per_page', 'offset', 'limit', 'pretty'];
}

/**
 * Convert and validate one filter value for a field type.
 *
 * @param string $type  Field type.
 * @param string $op    Operator.
 * @param mixed  $value Raw value.
 * @param string $field Field name for error messages.
 *
 * @return mixed
 *
 * @throws RestApiError
 */
function restapi_cast_filter_value(string $type, string $op, mixed $value, string $field): mixed {
	if (!is_scalar($value)) {
		throw new RestApiError(400, 'Invalid filter', 'filter[' . $field . '] must be a scalar value');
	}

	$value = trim((string) $value);

	if (strlen($value) > 255) {
		throw new RestApiError(400, 'Invalid filter', 'filter[' . $field . '] is too long');
	}

	if ($op === 'like') {
		return str_replace(['\\', '%', '_', '*'], ['\\\\', '\\%', '\\_', '%'], $value);
	}

	switch ($type) {
		case 'int':
			if (!preg_match('/^-?\d{1,18}$/', $value)) {
				throw new RestApiError(400, 'Invalid filter', 'filter[' . $field . '] must be an integer');
			}

			return (int) $value;
		case 'float':
			if (!is_numeric($value)) {
				throw new RestApiError(400, 'Invalid filter', 'filter[' . $field . '] must be a number');
			}

			return (float) $value;
		case 'bool':
			$bool = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

			if ($bool === null) {
				throw new RestApiError(400, 'Invalid filter', 'filter[' . $field . '] must be true or false');
			}

			return $bool ? 1 : 0;
		case 'datetime':
			$ts = ctype_digit($value) ? (int) $value : strtotime($value);

			if ($ts === false) {
				throw new RestApiError(400, 'Invalid filter', 'filter[' . $field . '] must be a date/time (ISO 8601 or unix time)');
			}

			return date('Y-m-d H:i:s', $ts);
		default:
			return $value;
	}
}

/**
 * Parse and validate collection parameters against a resource.
 *
 * @param array<string,array<string,mixed>> $fields Fields visible to the caller.
 * @param array<string,mixed>               $res    Resource.
 * @param array<string,mixed>               $params Query parameters ($_GET).
 * @param bool                              $single Single item request.
 *
 * @return array{fields:array<string>,filters:array<int,array>,sort:array<int,array{0:string,1:string}>,search:string,page:int,per_page:int,offset:int,paging:string}
 *
 * @throws RestApiError
 */
function restapi_parse_query(array $fields, array $res, array $params, bool $single = false): array {
	foreach (array_keys($params) as $param) {
		if (!in_array($param, restapi_list_params(), true)) {
			throw new RestApiError(400, 'Unknown parameter', 'Unknown query parameter "' . $param . '". Allowed: ' . implode(', ', restapi_list_params()));
		}
	}

	$out = [
		'fields'   => [],
		'filters'  => [],
		'sort'     => [],
		'search'   => '',
		'page'     => 1,
		'per_page' => 1,
		'offset'   => 0,
		'paging'   => 'page',
	];

	// fields
	if (isset($params['fields']) && $params['fields'] !== '') {
		if (!is_string($params['fields'])) {
			throw new RestApiError(400, 'Invalid fields', 'fields must be a comma separated list');
		}

		$wanted = array_filter(array_map('trim', explode(',', $params['fields'])), 'restapi_is_nonempty_string');

		if (in_array('*', $wanted, true)) {
			$wanted = array_keys($fields);
		}

		foreach ($wanted as $name) {
			if (!isset($fields[$name])) {
				throw new RestApiError(400, 'Unknown field', 'Unknown field "' . $name . '". Valid fields: ' . implode(', ', array_keys($fields)), ['valid_fields' => array_keys($fields)]);
			}
		}

		$out['fields'] = array_values(array_unique($wanted));
	} elseif ($single) {
		$out['fields'] = array_keys($fields);
	} else {
		$out['fields'] = array_values(array_filter($res['default_fields'], function (string $name) use ($fields): bool {
			return isset($fields[$name]);
		}));
	}

	if (!in_array('id', $out['fields'], true) && isset($fields['id'])) {
		array_unshift($out['fields'], 'id');
	}

	// filters
	if (isset($params['filter'])) {
		if (!is_array($params['filter'])) {
			throw new RestApiError(400, 'Invalid filter', 'Use filter[field]=value or filter[field][op]=value');
		}

		foreach ($params['filter'] as $name => $spec) {
			$name = (string) $name;

			if (!isset($fields[$name])) {
				throw new RestApiError(400, 'Unknown filter field', 'Cannot filter on "' . $name . '"', ['valid_fields' => array_keys($fields)]);
			}

			$field = $fields[$name];

			if (!cacti_sizeof($field['ops'])) {
				throw new RestApiError(400, 'Filter not supported', 'Field "' . $name . '" cannot be filtered');
			}

			if (!is_array($spec)) {
				$op = 'eq';

				if (in_array('in', $field['ops'], true) && $field['type'] === 'int' && strpos((string) $spec, ',') !== false) {
					$op = 'in';
				}

				$spec = [$op => $spec];
			}

			foreach ($spec as $op => $raw) {
				$op = (string) $op;

				if (!in_array($op, $field['ops'], true)) {
					throw new RestApiError(400, 'Operator not supported', 'filter[' . $name . '][' . $op . '] is not supported. Allowed: ' . implode(', ', $field['ops']));
				}

				if ($op === 'in') {
					$items = array_filter(array_map('trim', explode(',', (string) (is_scalar($raw) ? $raw : ''))), 'restapi_is_nonempty_string');

					if (!cacti_sizeof($items) || cacti_sizeof($items) > 100) {
						throw new RestApiError(400, 'Invalid filter', 'filter[' . $name . '][in] needs 1 to 100 comma separated values');
					}

					$values = [];

					foreach ($items as $item) {
						$values[] = restapi_cast_filter_value($field['type'], 'eq', $item, $name);
					}
				} else {
					$values = [restapi_cast_filter_value($field['type'], $op, $raw, $name)];
				}

				$out['filters'][] = [$name, $op, $values];
			}
		}
	}

	// search
	if (isset($params['search']) && $params['search'] !== '') {
		if (!is_string($params['search']) || strlen($params['search']) > 128) {
			throw new RestApiError(400, 'Invalid search', 'search must be a string of at most 128 characters');
		}

		$out['search'] = trim($params['search']);
	}

	// sort
	$sort = (isset($params['sort']) && $params['sort'] !== '') ? $params['sort'] : $res['default_sort'];

	if (!is_string($sort)) {
		throw new RestApiError(400, 'Invalid sort', 'sort must be a comma separated list of fields, prefix with - for descending');
	}

	foreach (array_filter(array_map('trim', explode(',', $sort)), 'restapi_is_nonempty_string') as $item) {
		$dir  = 'ASC';
		$name = $item;

		if ($item[0] === '-') {
			$dir  = 'DESC';
			$name = substr($item, 1);
		} elseif ($item[0] === '+') {
			$name = substr($item, 1);
		}

		if (!isset($fields[$name]) || empty($fields[$name]['sort'])) {
			throw new RestApiError(400, 'Invalid sort', 'Cannot sort on "' . $name . '"');
		}

		$out['sort'][] = [$name, $dir];
	}

	// paging: page and per_page, or offset and limit for any row range
	if (!$single) {
		$limits    = restapi_page_size_limits();
		$by_offset = isset($params['offset']) || isset($params['limit']);

		if ($by_offset && (isset($params['page']) || isset($params['per_page']))) {
			throw new RestApiError(400, 'Invalid paging', 'Use either page and per_page, or offset and limit, not both');
		}

		$size_name = $by_offset ? 'limit' : 'per_page';
		$size      = restapi_bounded_int($params[$size_name] ?? $limits['default'], 1, $limits['max']);

		if ($size === null) {
			throw new RestApiError(400, 'Invalid ' . $size_name, $size_name . ' must be between 1 and ' . $limits['max']);
		}

		if ($by_offset) {
			$offset = restapi_bounded_int($params['offset'] ?? 0, 0, RESTAPI_OFFSET_CEILING);

			if ($offset === null) {
				throw new RestApiError(400, 'Invalid offset', 'offset must be an integer between 0 and ' . RESTAPI_OFFSET_CEILING);
			}

			$page = intdiv($offset, $size) + 1;
		} else {
			$page = restapi_bounded_int($params['page'] ?? 1, 1, RESTAPI_OFFSET_CEILING);

			if ($page === null) {
				throw new RestApiError(400, 'Invalid page', 'page must be an integer between 1 and ' . RESTAPI_OFFSET_CEILING);
			}

			$offset = ($page - 1) * $size;
		}

		$out['page']     = $page;
		$out['per_page'] = $size;
		$out['offset']   = $offset;
		$out['paging']   = $by_offset ? 'offset' : 'page';
	}

	return $out;
}

/**
 * Build the WHERE clause and parameters for a SQL backed resource.
 *
 * @param array<string,mixed>               $res     Resource.
 * @param array<string,array<string,mixed>> $fields  Visible fields.
 * @param array<string,mixed>               $query   Parsed query.
 * @param int                               $user_id Caller.
 *
 * @return array{0:string,1:array<int,mixed>}
 */
function restapi_build_where(array $res, array $fields, array $query, int $user_id): array {
	$clauses = [];
	$params  = [];

	if ($res['where'] !== '') {
		$clauses[] = '(' . $res['where'] . ')';
	}

	foreach (restapi_acl_where($res['acl'], $user_id) as $clause) {
		$clauses[] = $clause;
	}

	if (!empty($res['acl_callback'])) {
		$extra = call_user_func($res['acl_callback'], $user_id);

		$clauses[] = (is_string($extra) && $extra !== '') ? '(' . $extra . ')' : '1 = 0';
	}

	$sql_ops = ['eq' => '=', 'ne' => '!=', 'gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<='];

	foreach ($query['filters'] as [$name, $op, $values]) {
		$expr = '(' . $fields[$name]['sql'] . ')';

		if ($op === 'in') {
			$clauses[] = $expr . ' IN (' . implode(', ', array_fill(0, count($values), '?')) . ')';
			$params    = array_merge($params, $values);
		} elseif ($op === 'like') {
			$clauses[] = $expr . ' LIKE ?';
			$params[]  = $values[0];
		} else {
			$clauses[] = $expr . ' ' . $sql_ops[$op] . ' ?';
			$params[]  = $values[0];
		}
	}

	if ($query['search'] !== '') {
		$search = [];

		foreach ($fields as $field) {
			if (!empty($field['search'])) {
				$search[] = '(' . $field['sql'] . ') LIKE ?';
				$params[] = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query['search']) . '%';
			}
		}

		if (cacti_sizeof($search)) {
			$clauses[] = '(' . implode(' OR ', $search) . ')';
		}
	}

	return [cacti_sizeof($clauses) ? 'WHERE ' . implode("\n\t\tAND ", $clauses) : '', $params];
}

/**
 * Cast a database row to the declared field types.
 *
 * @param array<string,mixed>               $row    Row.
 * @param array<string,array<string,mixed>> $fields Field definitions.
 * @param array<string>                     $want   Fields to keep.
 *
 * @return array<string,mixed>
 */
function restapi_format_row(array $row, array $fields, array $want): array {
	$out = [];

	foreach ($want as $name) {
		$value = $row[$name] ?? null;

		if ($value === null) {
			$out[$name] = null;

			continue;
		}

		switch ($fields[$name]['type']) {
			case 'int':
				$out[$name] = is_numeric($value) ? (int) $value : null;

				break;
			case 'float':
				$out[$name] = is_numeric($value) ? (float) $value : null;

				break;
			case 'bool':
				$out[$name] = is_bool($value) ? $value : ((string) $value === '1' || $value === 'on' || $value === 1);

				break;
			case 'datetime':
				if ($value === '' || strpos((string) $value, '0000-00-00') === 0) {
					$out[$name] = null;
				} else {
					$ts         = is_numeric($value) ? (int) $value : strtotime((string) $value);
					$out[$name] = $ts === false ? null : date('c', $ts);
				}

				break;
			default:
				$out[$name] = (string) $value;
		}
	}

	return $out;
}

/**
 * Add hypermedia links to a formatted row.
 *
 * @param array<string,mixed> $row Formatted row (must include id).
 * @param array<string,mixed> $res Resource.
 *
 * @return array<string,mixed>
 */
function restapi_add_links(array $row, array $res): array {
	if (!isset($row['id']) || ($res['item'] ?? true) === false) {
		return $row;
	}

	$base  = restapi_base_url();
	$links = ['self' => $base . '/' . $res['path'] . '/' . $row['id']];

	foreach ($res['links'] as $name => $template) {
		$links[$name] = $base . '/' . str_replace('{id}', (string) $row['id'], $template);
	}

	foreach (array_keys($res['children']) as $child) {
		$links[$child] = $base . '/' . $res['path'] . '/' . $row['id'] . '/' . $child;
	}

	$row['_links'] = $links;

	return $row;
}

/**
 * Apply validated filters, search, sort and paging in PHP. Used for plugin
 * handler resources whose rows do not come from a single SQL query.
 *
 * @param array<int,array<string,mixed>>    $rows   Formatted rows.
 * @param array<string,array<string,mixed>> $fields Visible fields.
 * @param array<string,mixed>               $query  Parsed query.
 *
 * @return array{0:array<int,array<string,mixed>>,1:int}
 */
function restapi_filter_rows(array $rows, array $fields, array $query): array {
	$rows = array_values(array_filter($rows, function (array $row) use ($fields, $query): bool {
		foreach ($query['filters'] as [$name, $op, $values]) {
			$value = $row[$name] ?? null;

			if ($fields[$name]['type'] === 'bool') {
				$value = $value ? 1 : 0;
			} elseif ($fields[$name]['type'] === 'datetime' && $value !== null) {
				$value = date('Y-m-d H:i:s', (int) strtotime((string) $value));
			}

			$ok = match ($op) {
				'eq'    => $value == $values[0],
				'ne'    => $value != $values[0],
				'in'    => in_array($value, $values, true),
				'gt'    => $value > $values[0],
				'gte'   => $value >= $values[0],
				'lt'    => $value < $values[0],
				'lte'   => $value <= $values[0],
				'like'  => (bool) preg_match('/^' . str_replace(['%', '_'], ['.*', '.'], preg_quote(stripslashes((string) $values[0]), '/')) . '$/i', (string) $value),
				default => false,
			};

			if (!$ok) {
				return false;
			}
		}

		if ($query['search'] !== '') {
			foreach ($fields as $name => $field) {
				if (!empty($field['search']) && stripos((string) ($row[$name] ?? ''), $query['search']) !== false) {
					return true;
				}
			}

			return false;
		}

		return true;
	}));

	if (cacti_sizeof($query['sort'])) {
		usort($rows, function (array $a, array $b) use ($query): int {
			foreach ($query['sort'] as [$name, $dir]) {
				$cmp = ($a[$name] ?? null) <=> ($b[$name] ?? null);

				if ($cmp !== 0) {
					return $dir === 'DESC' ? -$cmp : $cmp;
				}
			}

			return 0;
		});
	}

	$total = count($rows);
	$rows  = array_slice($rows, $query['offset'] ?? ($query['page'] - 1) * $query['per_page'], $query['per_page']);

	return [$rows, $total];
}

/**
 * Run a collection or single item query for a resource.
 *
 * @param array<string,mixed> $res     Resource.
 * @param int                 $user_id Caller.
 * @param array<string,mixed> $params  Query parameters.
 * @param array<int,array>    $forced  Extra filters [field, op, values] (parent id, item id).
 * @param bool                $single  Return one item.
 *
 * @return array{data:mixed,total:int,query:array<string,mixed>}
 *
 * @throws RestApiError
 */
function restapi_run_query(array $res, int $user_id, array $params, array $forced = [], bool $single = false): array {
	$fields = restapi_resource_fields($res, $user_id);
	$query  = restapi_parse_query($fields, $res, $params, $single);

	foreach ($forced as $filter) {
		if (!isset($fields[$filter[0]]) && !isset($res['fields'][$filter[0]])) {
			throw new RestApiError(500, 'Resource misconfigured', 'Unknown relation field ' . $filter[0]);
		}

		if (!isset($fields[$filter[0]])) {
			$fields[$filter[0]] = restapi_normalize_resource(['name' => 'x', 'fields' => [$filter[0] => $res['fields'][$filter[0]]]])['fields'][$filter[0]];
		}

		$query['filters'][] = $filter;
	}

	if (!empty($res['handler'])) {
		$context = new RestApiContext($user_id, $res, $query['filters'], $query['search']);
		$rows    = call_user_func($res['handler'], $context);
		$rows    = is_array($rows) ? $rows : [];

		$formatted = [];

		foreach ($rows as $row) {
			if (is_array($row)) {
				$formatted[] = restapi_format_row($row, $fields, array_keys($fields));
			}
		}

		[$rows, $total] = restapi_filter_rows($formatted, $fields, $query);

		$data = [];

		foreach ($rows as $row) {
			$data[] = restapi_add_links(array_intersect_key($row, array_flip($query['fields'])), $res);
		}
	} else {
		[$where, $sql_params] = restapi_build_where($res, $fields, $query, $user_id);

		$select = [];

		foreach ($query['fields'] as $name) {
			$select[] = $fields[$name]['sql'] . ' AS `' . $name . '`';
		}

		$order = [];

		foreach ($query['sort'] as [$name, $dir]) {
			$order[] = '(' . $fields[$name]['sql'] . ') ' . $dir;
		}

		$order[] = $res['id'] . ' ASC';

		foreach ((array) ($res['key'] ?? []) as $ref) {
			if ($ref !== $res['id']) {
				$order[] = $ref . ' ASC';
			}
		}

		$cnn = restapi_resource_connection($res);

		$result = db_fetch_assoc_prepared('SELECT ' . implode(', ', $select) . '
			FROM ' . $res['from'] . '
			' . $where . '
			ORDER BY ' . implode(', ', $order) . '
			LIMIT ' . (int) $query['offset'] . ', ' . (int) $query['per_page'],
			$sql_params, true, $cnn);

		if ($result === false) {
			throw new RestApiError(500, 'Query failed', 'The query could not be completed. See the Cacti log for details.');
		}

		$rows = restapi_rows($result);

		if ($single) {
			$total = cacti_sizeof($rows);
		} else {
			$total = (int) db_fetch_cell_prepared('SELECT COUNT(*)
				FROM ' . $res['from'] . '
				' . $where,
				$sql_params, '', true, $cnn);
		}

		$data = [];

		foreach ($rows as $row) {
			$data[] = restapi_add_links(restapi_format_row($row, $fields, $query['fields']), $res);
		}
	}

	if ($single) {
		if (!cacti_sizeof($data)) {
			throw new RestApiError(404, 'Not Found', 'No such ' . $res['title'] . ' or you do not have access to it');
		}

		return ['data' => $data[0], 'total' => 1, 'query' => $query];
	}

	return ['data' => $data, 'total' => $total, 'query' => $query];
}

/**
 * Paging metadata for a collection response.
 *
 * @param array<string,mixed> $query Parsed query.
 * @param int                 $total Total rows.
 *
 * @return array{total:int,page:int,per_page:int,pages:int,offset:int,limit:int}
 */
function restapi_page_meta(array $query, int $total): array {
	return [
		'total'    => $total,
		'page'     => (int) $query['page'],
		'per_page' => (int) $query['per_page'],
		'pages'    => max(1, (int) ceil($total / $query['per_page'])),
		'offset'   => (int) $query['offset'],
		'limit'    => (int) $query['per_page'],
	];
}

/**
 * Pagination links for a collection response. Requests that paged with
 * offset and limit get offset links; the others get page links.
 *
 * @param string              $path   Resource path relative to /v1.
 * @param array<string,mixed> $params Original query parameters.
 * @param int                 $page   Current page.
 * @param int                 $per    Page size.
 * @param int                 $total  Total rows.
 * @param int|null            $offset Row offset of an offset and limit request.
 *
 * @return array<string,string>
 */
function restapi_page_links(string $path, array $params, int $page, int $per, int $total, ?int $offset = null): array {
	$base = restapi_base_url() . '/' . $path;

	if ($offset !== null) {
		$build = function (int $o) use ($base, $params, $per): string {
			$params['offset'] = $o;
			$params['limit']  = $per;

			return $base . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
		};

		$links = [
			'self'  => $build($offset),
			'first' => $build(0),
			'last'  => $build(max(0, $total - $per)),
		];

		if ($offset > 0) {
			$links['prev'] = $build(max(0, min($offset, $total) - $per));
		}

		if ($offset + $per < $total) {
			$links['next'] = $build($offset + $per);
		}

		return $links;
	}

	$pages = max(1, (int) ceil($total / $per));
	$build = function (int $p) use ($base, $params, $per): string {
		$params['page']     = $p;
		$params['per_page'] = $per;

		return $base . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
	};

	$links = [
		'self'  => $build($page),
		'first' => $build(1),
		'last'  => $build($pages),
	];

	if ($page > 1) {
		$links['prev'] = $build(min($page - 1, $pages));
	}

	if ($page < $pages) {
		$links['next'] = $build($page + 1);
	}

	return $links;
}
