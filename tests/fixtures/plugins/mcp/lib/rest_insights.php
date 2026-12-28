<?php

function mcp_rest_insights(int $user): array {
	return [
		'cacti-forecast-capacity' => [
			'label'        => 'Forecast',
			'description'  => 'Graph projection',
			'inputSchema'  => [
				'properties' => ['name' => ['type' => 'string'], 'capacity' => ['type' => 'number']],
				'required'   => ['name', 'capacity'],
			],
			'outputSchema' => ['type' => 'object'],
		],
	];
}
