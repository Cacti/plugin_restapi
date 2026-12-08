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
 * A proto3 description of the API, built per caller like openapi.json.
 * The HTTP API is the gRPC HTTP/JSON transcoding of this service: JSON
 * members carry each field's lowerCamelCase json_name, and the protobuf
 * names are accepted in requests too, so a gRPC gateway or a generated
 * client can be pointed at it. Field numbers follow the order of
 * the resource definition, not the caller's visible subset, so they do not
 * change from one user to another.
 */

/**
 * A proto identifier in UpperCamelCase.
 *
 * @param string $text Source text.
 *
 * @return string
 */
function restapi_proto_camel(string $text): string {
	$name = str_replace(' ', '', ucwords((string) preg_replace('/[^A-Za-z0-9]+/', ' ', $text)));

	return preg_match('/^[A-Za-z]/', $name) ? $name : 'R' . $name;
}

/**
 * Protobuf type of a field.
 *
 * @param string $type Field type.
 *
 * @return string
 */
function restapi_proto_type(string $type): string {
	return match ($type) {
		'int'      => 'int64',
		'float'    => 'double',
		'bool'     => 'bool',
		'datetime' => 'google.protobuf.Timestamp',
		default    => 'string',
	};
}

/**
 * A comment block, one // line per line of text.
 *
 * @param string $text   Text.
 * @param string $indent Indentation.
 *
 * @return string
 */
function restapi_proto_comment(string $text, string $indent = ''): string {
	$out = '';

	foreach (explode("\n", wordwrap(trim(str_replace(["\r", '*/'], ['', '* /'], $text)), 76)) as $line) {
		$out .= $indent . '// ' . $line . "\n";
	}

	return $text === '' ? '' : $out;
}

/**
 * The List request message.
 *
 * @param string $name Message name.
 *
 * @return string
 */
function restapi_proto_list_request(string $name): string {
	return "message $name {\n" .
		"  // AIP-160 filter.\n  string filter = 1;\n" .
		"  // AIP-132 order: \"field desc, other\".\n  string order_by = 2;\n" .
		"  int32 page_size = 3;\n  string page_token = 4;\n" .
		"  // AIP-158 rows to skip.\n  int32 skip = 5;\n" .
		"  google.protobuf.FieldMask read_mask = 6;\n}\n\n";
}

/**
 * Unique message and List method names for each resource. Plugin
 * collections are prefixed with the plugin name; a clash still left is
 * resolved with a suffix.
 *
 * @param array<string,RestapiResource> $resources Resources keyed by path.
 *
 * @return array{0:array<string,string>,1:array<string,string>} Message names and plurals, keyed by path.
 */
function restapi_proto_names(array $resources): array {
	$used    = [];
	$names   = [];
	$plurals = [];

	foreach ($resources as $path => $res) {
		$base   = restapi_proto_camel(str_replace('.', '', $res['schema']));
		$plural = restapi_proto_camel(($res['plugin'] !== '' ? $res['plugin'] . '-' : '') . $res['name']);

		while (isset($used[$base])) {
			$base .= 'X';
		}

		$used[$base] = true;

		while (isset($used['List' . $plural])) {
			$plural .= 'X';
		}

		$used['List' . $plural] = true;
		$names[$path]           = $base;
		$plurals[$path]         = $plural;
	}

	return [$names, $plurals];
}

/**
 * Build the proto3 document for a user.
 *
 * @param int    $user_id User id.
 * @param string $scopes  Key scopes.
 *
 * @return string
 */
function restapi_proto_spec(int $user_id, string $scopes = '*'): string {
	return restapi_proto_document(restapi_user_resources($user_id, $scopes), $user_id);
}

/**
 * Build the proto3 document for a set of resources.
 *
 * @param array<string,RestapiResource> $resources Resources keyed by path.
 * @param int                           $user_id   User whose visible fields are described.
 *
 * @return string
 */
function restapi_proto_document(array $resources, int $user_id): string {
	$info      = plugin_restapi_version();
	$rpcs      = '';
	$messages  = '';

	[$names, $plurals] = restapi_proto_names($resources);

	// child collections that can also be read through a parent: graphs under devices/*/graphs
	$nested = [];

	foreach ($resources as $res) {
		foreach ($res['children'] as $child => $rel) {
			$child_res = restapi_resource($rel['resource'], $res['plugin']);

			if ($child_res !== null && $res['item'] && $child_res['item'] && isset($names[$child_res['path']])) {
				$nested[$child_res['path']][] = [$res['path'], $child, restapi_snake_name($names[$res['path']])];
			}
		}
	}

	foreach ($resources as $res) {
		$msg     = $names[$res['path']];
		$plural  = $plurals[$res['path']];
		$fields  = restapi_resource_fields($res, $user_id);
		$numbers = array_flip(array_keys($res['fields']));
		$type    = RESTAPI_ERROR_DOMAIN . '/' . $msg;
		$extra   = $nested[$res['path']] ?? [];

		$bindings = function (string $suffix) use ($extra): string {
			$out = '';

			foreach ($extra as [$parent_path, $child]) {
				$out .= "\n      additional_bindings { get: \"/" . RESTAPI_API_VERSION . '/{name=' . $parent_path . '/*/' . $child . '/*}' . $suffix . '" }';
			}

			return $out === '' ? '' : $out . "\n    ";
		};

		$messages .= restapi_proto_comment($res['title'] . '. ' . $res['description']);
		$messages .= "message $msg {\n";

		if ($res['item']) {
			$singular  = strtolower((string) preg_replace('/([a-z])([A-Z])/', '$1_$2', $msg));
			$messages .= "  option (google.api.resource) = {\n    type: \"$type\"\n    pattern: \"" . $res['path'] . '/{' . $singular . "}\"\n";

			foreach ($extra as [$parent_path, $child, $parent_var]) {
				$messages .= '    pattern: "' . $parent_path . '/{' . $parent_var . '}/' . $child . '/{' . $singular . "}\"\n";
			}

			$messages .= "  };\n\n";
			$messages .= '  // Resource name, such as ' . $res['path'] . "/12.\n";
			$messages .= "  string name = 1 [(google.api.field_behavior) = IDENTIFIER];\n";
		}

		foreach ($fields as $fname => $field) {
			$messages .= restapi_proto_comment($field['description'], '  ');
			$messages .= '  optional ' . restapi_proto_type($field['type']) . ' ' . $fname . ' = ' . ($numbers[$fname] + 2) . ";\n";
		}

		$messages .= "}\n\n";
		$messages .= restapi_proto_list_request('List' . $plural . 'Request');
		$messages .= 'message List' . $plural . "Response {\n  repeated $msg " . restapi_collection_key($res) . " = 1;\n  string next_page_token = 2;\n  int32 total_size = 3;\n}\n\n";

		$rpcs .= '  rpc List' . $plural . '(List' . $plural . 'Request) returns (List' . $plural . "Response) {\n    option (google.api.http) = { get: \"/" . RESTAPI_API_VERSION . '/' . $res['path'] . "\" };\n  }\n\n";

		if (!$res['item']) {
			continue;
		}

		$messages .= "message Get{$msg}Request {\n  string name = 1 [\n    (google.api.field_behavior) = REQUIRED,\n    (google.api.resource_reference).type = \"$type\"\n  ];\n  google.protobuf.FieldMask read_mask = 2;\n}\n\n";

		$rpcs .= "  rpc Get$msg(Get{$msg}Request) returns ($msg) {\n    option (google.api.http) = { get: \"/" . RESTAPI_API_VERSION . '/{name=' . $res['path'] . '/*}"' . $bindings('') . " };\n  }\n\n";

		foreach ($res['children'] as $child => $rel) {
			$child_res = restapi_resource($rel['resource'], $res['plugin']);

			if ($child_res === null || !isset($names[$child_res['path']])) {
				continue;
			}

			$child_plural = $plurals[$child_res['path']];
			$rpc          = 'List' . restapi_proto_camel($child) . 'Of' . $msg;
			$request      = $rpc . 'Request';

			$messages .= "message $request {\n  // Parent resource name, such as " . $res['path'] . "/12.\n  string parent = 1 [(google.api.field_behavior) = REQUIRED];\n" .
				"  string filter = 2;\n  string order_by = 3;\n  int32 page_size = 4;\n  string page_token = 5;\n  int32 skip = 6;\n  google.protobuf.FieldMask read_mask = 7;\n}\n\n";

			$rpcs .= "  rpc $rpc($request) returns (List{$child_plural}Response) {\n    option (google.api.http) = { get: \"/" . RESTAPI_API_VERSION . '/{parent=' . $res['path'] . '/*}/' . $child . "\" };\n  }\n\n";
		}

		$custom = [];
		$window = [
			['string', 'timespan', 'A Cacti time span id or name, from /v1/timespans. Not with start or end.'],
			['string', 'anchor', 'What a time span ends at: poller (the last poller run, the default) or now.'],
			['string', 'start', 'Start of the window: unix time, an ISO 8601 date or a relative time such as -1d.'],
			['string', 'end', 'End of the window, in the same forms as start.'],
			['int32', 'rra_id', 'Round robin archive to read, instead of the one Cacti chooses.'],
		];

		if ($res['path'] === 'graphs') {
			$custom = [
				'Render' . $msg           => ['render', 'google.api.HttpBody', 'A rendered PNG or SVG image.', array_merge([
					['string', 'format', 'png (the default) or svg.'],
					['int32', 'width', 'Graph width in pixels, 50 to 3000.'],
					['int32', 'height', 'Graph height in pixels, 30 to 3000.'],
					['bool', 'legend', 'False to draw the graph without its legend.'],
				], $window)],
				'Export' . $msg           => ['export', 'google.protobuf.Struct', 'The data behind the graph, as Cacti\'s graph export.', array_merge([
					['string', 'columns', 'Comma separated export columns to return, from :listColumns; all by default.'],
					['string', 'format', 'json (the default) or csv.'],
				], $window)],
				'List' . $msg . 'Columns' => ['listColumns', 'google.protobuf.Struct', 'The export columns of one graph.', []],
			];
		} elseif ($res['path'] === 'graphTemplates') {
			$custom = ['List' . $msg . 'Columns' => ['listColumns', 'google.protobuf.Struct', 'The export columns every graph of this template returns.', []]];
		}

		foreach ($custom as $rpc => [$method, $returns, $doc, $options]) {
			$request = $rpc . 'Request';
			$fields  = '';

			// query parameters bind to the request fields not in the path (gRPC transcoding)
			foreach ($options as $number => [$field_type, $field_name, $field_doc]) {
				$fields .= restapi_proto_comment($field_doc, '  ') . '  ' . $field_type . ' ' . $field_name . ' = ' . ($number + 2) . ";\n";
			}

			$messages .= "message $request {\n  string name = 1 [\n    (google.api.field_behavior) = REQUIRED,\n    (google.api.resource_reference).type = \"$type\"\n  ];\n" . $fields . "}\n\n";
			$rpcs .= restapi_proto_comment($doc, '  ');
			$rpcs .= "  rpc $rpc($request) returns ($returns) {\n    option (google.api.http) = { get: \"/" . RESTAPI_API_VERSION . '/{name=' . $res['path'] . "/*}:$method\"" . $bindings(':' . $method) . " };\n  }\n\n";
		}
	}

	$meta = '';

	foreach (['Me' => 'me', 'Version' => 'version', 'Health' => 'health', 'Timespans' => 'timespans'] as $verb => $path) {
		$meta .= "  rpc Get$verb(google.protobuf.Empty) returns (google.protobuf.Struct) {\n    option (google.api.http) = { get: \"/" . RESTAPI_API_VERSION . '/' . $path . "\" };\n  }\n\n";
	}

	return '// Cacti REST API ' . ($info['version'] ?? '') . ", generated for the calling account: only the\n" .
		"// collections and fields it may see are listed. JSON over HTTP uses each field's\n" .
		"// lowerCamelCase json_name; requests may also use the protobuf names. Errors are google.rpc.Status with an ErrorInfo detail in domain\n" .
		'// ' . RESTAPI_ERROR_DOMAIN . ".\n\n" .
		"syntax = \"proto3\";\n\npackage cacti.restapi." . RESTAPI_API_VERSION . ";\n\n" .
		"import \"google/api/annotations.proto\";\nimport \"google/api/field_behavior.proto\";\n" .
		"import \"google/api/httpbody.proto\";\nimport \"google/api/resource.proto\";\nimport \"google/protobuf/empty.proto\";\n" .
		"import \"google/protobuf/field_mask.proto\";\nimport \"google/protobuf/struct.proto\";\nimport \"google/protobuf/timestamp.proto\";\n\n" .
		"// Read-only access to Cacti. Every method is an HTTP GET.\nservice CactiApi {\n" .
		$meta . rtrim($rpcs) . "\n}\n\n" . rtrim($messages) . "\n";
}
