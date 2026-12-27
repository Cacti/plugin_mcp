<?php
/* SPDX-FileCopyrightText: 2026 Thomas Vincent
 * SPDX-License-Identifier: GPL-2.0-or-later */

/* Built-in abilities that answer questions about the monitored network rather
 * than list its inventory: the data behind a graph, and what is wrong now. */

require_once __DIR__ . '/registry.php';
require_once __DIR__ . '/capability_guard.php';

const MCP_GRAPH_HOURS_DEFAULT  = 24;
const MCP_GRAPH_HOURS_MAX      = 8784;
const MCP_GRAPH_POINTS_DEFAULT = 24;
const MCP_GRAPH_POINTS_MAX     = 200;
const MCP_GRAPH_SERIES_MAX     = 50;

/* Cacti parses a whole export in memory at roughly 0.7 KB a value, so an export stays near 80 MB. */
const MCP_GRAPH_VALUES_MAX = 100000;

/* Graph item types that draw a series: LINE1 to LINE3, AREA, STACK, and LINE:STACK. */
const MCP_GRAPH_SERIES_TYPES = [4, 5, 6, 7, 8, 20];

const MCP_PROBLEMS_DEFAULT = 25;
const MCP_PROBLEMS_MAX     = 100;

/* Seconds without a status report after which pollers.php shows a collector as Heartbeat. */
const MCP_POLLER_SILENT_SECONDS = 310;

/* Thresholds are read newest first in batches until enough of them are on graphs the user may see. */
const MCP_THRESHOLD_BATCH   = 200;
const MCP_THRESHOLD_BATCHES = 10;

/**
 * Register the graph data and current problems abilities.
 *
 * @param AbilitiesRegistry $registry Target registry.
 * @return void
 */
function mcp_register_monitoring(AbilitiesRegistry $registry) : void {
	$annotations = ['readOnly' => true, 'destructive' => false, 'idempotent' => true];
	$nullable    = fn (string $type) => ['type' => [$type, 'null']];
	$text        = ['type' => 'string'];
	$list        = fn (array $properties, int $max) => ['type' => 'array', 'items' => mcp_object_schema($properties), 'maxItems' => $max];

	$registry->register('cacti-get-graph-data', [
		'label'       => 'Get graph data',
		'description' => 'Summarise the data behind one permitted graph, for example graphs/34, over a time range: the minimum, '
			. 'maximum, average and latest value of each series, and a short trend. Values are in the unit the graph plots, which '
			. 'can differ from the unit of a threshold on the same data. It returns at most 50 series; truncated says there are more. Older data is usually stored as averages over longer '
			. 'steps, so short peaks in it read lower than they were. omittedSeriesCount counts drawn series Cacti cannot export.',
		'category'     => 'inventory',
		'input_schema' => [
			'type'       => 'object',
			'properties' => [
				'name'  => ['type' => 'string', 'pattern' => '^graphs/[1-9][0-9]{0,9}$', 'maxLength' => 32],
				'hours' => [
					'type'        => 'integer', 'minimum' => 1, 'maximum' => MCP_GRAPH_HOURS_MAX,
					'description' => 'Length of the time range. Default: ' . MCP_GRAPH_HOURS_DEFAULT . '.',
				],
				'endTime' => [
					'type'        => 'string', 'maxLength' => 25,
					'pattern'     => '^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(Z|[+-][0-9]{2}:[0-9]{2})$',
					'description' => 'End of the time range in RFC 3339, for example 2026-01-31T18:00:00Z. Default and latest: now.',
				],
				'points' => [
					'type'        => 'integer', 'minimum' => 0, 'maximum' => MCP_GRAPH_POINTS_MAX,
					'description' => 'Most trend points per series; 0 for the summary only. Default: ' . MCP_GRAPH_POINTS_DEFAULT . '.',
				],
			],
			'required'             => ['name'],
			'additionalProperties' => false,
		],
		'output_schema' => mcp_object_schema([
			'graph'         => $text,
			'title'         => $text,
			'device'        => $nullable('string'),
			'verticalLabel' => $text,
			'startTime'     => $nullable('string'),
			'endTime'       => $nullable('string'),
			'stepSeconds'   => ['type' => 'integer'],
			'series'        => $list([
				'name'        => $text,
				'label'       => $text,
				'minimum'     => $nullable('number'),
				'minimumTime' => $nullable('string'),
				'maximum'     => $nullable('number'),
				'maximumTime' => $nullable('string'),
				'average'     => $nullable('number'),
				'latest'      => $nullable('number'),
				'latestTime'  => $nullable('string'),
				'valueCount'  => ['type' => 'integer'],
				'gapCount'    => ['type' => 'integer'],
				'points'      => $list(['time' => $nullable('string'), 'average' => $nullable('number')], MCP_GRAPH_POINTS_MAX),
			], MCP_GRAPH_SERIES_MAX),
			'omittedSeriesCount' => ['type' => 'integer'],
			'truncated'          => ['type' => 'boolean'],
		]),
		'annotations' => $annotations,
		// Cacti shows graph values to realm 7 only; realm 5 manages graphs without seeing their data.
		'permission' => fn (int $user) => is_realm_allowed(MCP_BUILTIN_REALMS['cacti-get-graph-data'], $user),
		'execute'    => fn (int $user, stdClass $args) => mcp_capability_guard_after_execute(
			'cacti-get-graph-data',
			mcp_graph_data($user, $args)
		),
	]);

	$registry->register('cacti-get-problems', [
		'label'       => 'Get current problems',
		'description' => 'List what is wrong now: enabled devices that are down, recovering or in error, data collectors that are '
			. 'down, recovering or silent, and thold thresholds in breach or waiting for acknowledgment. Thresholds on devices '
			. 'that are not up are left out, because thold does not check them. Threshold values are in the unit thold stores. '
			. 'Read notChecked before concluding that nothing is wrong: it names the checks this user cannot make. When polling is late, the states are out of date.',
		'category'     => 'system',
		'input_schema' => [
			'type'       => 'object',
			'properties' => [
				'limit' => [
					'type'        => 'integer', 'minimum' => 1, 'maximum' => MCP_PROBLEMS_MAX,
					'description' => 'Most entries in each list. Default: ' . MCP_PROBLEMS_DEFAULT . '.',
				],
			],
			'additionalProperties' => false,
		],
		'output_schema' => mcp_object_schema([
			'checkTime' => $nullable('string'),
			'polling'   => mcp_object_schema([
				'enabled'     => ['type' => 'boolean'],
				'lastRunTime' => $nullable('string'),
				'late'        => ['type' => 'boolean'],
			]),
			'devices' => $list([
				'name'        => $text,
				'displayName' => $text,
				'hostname'    => $text,
				'state'       => $text,
				'site'        => $nullable('string'),
				'lastError'   => $nullable('string'),
				'failTime'    => $nullable('string'),
			], MCP_PROBLEMS_MAX),
			'pollers' => $list([
				'name'           => $text,
				'displayName'    => $text,
				'hostname'       => $text,
				'state'          => $text,
				'lastStatusTime' => $nullable('string'),
			], MCP_PROBLEMS_MAX),
			'thresholds' => $list([
				'name'         => $text,
				'displayName'  => $text,
				'severity'     => ['type' => 'string', 'enum' => ['ALERT', 'WARNING', 'PENDING', 'ACKNOWLEDGMENT_REQUIRED']],
				'direction'    => $nullable('string'),
				'graph'        => $nullable('string'),
				'device'       => $nullable('string'),
				'currentValue' => $nullable('string'),
				'highLimit'    => $nullable('string'),
				'lowLimit'     => $nullable('string'),
				'changeTime'   => $nullable('string'),
			], MCP_PROBLEMS_MAX),
			'truncated'  => ['type' => 'array', 'items' => $text, 'maxItems' => 3],
			'notChecked' => $list([
				'check'  => $text,
				'reason' => ['type' => 'string', 'enum' => ['PERMISSION_DENIED', 'NOT_INSTALLED']],
			], 3),
		]),
		'annotations' => $annotations,
		'permission'  => fn (int $user) => is_realm_allowed(MCP_BUILTIN_REALMS['cacti-get-problems'], $user)
			|| is_realm_allowed(MCP_BUILTIN_REALMS['cacti-list-graphs'], $user),
		'execute' => fn (int $user, stdClass $args) => mcp_capability_guard_after_execute(
			'cacti-get-problems',
			mcp_problems($user, (int) ($args->limit ?? MCP_PROBLEMS_DEFAULT))
		),
	]);
}

/**
 * The end of the requested time range as a Unix time, at most now.
 *
 * @param ?string $value RFC 3339 time that matches the input pattern, or null for now.
 * @return int Unix time.
 * @throws AbilitiesError When the date does not exist or lies before 1970.
 */
function mcp_graph_end_time(?string $value) : int {
	if ($value === null) {
		return time();
	}
	$time   = DateTimeImmutable::createFromFormat('Y-m-d\TH:i:sP', $value);
	$errors = DateTimeImmutable::getLastErrors();

	// PHP moves a date such as 31 February into March and only warns about it.
	if ($time === false || ($errors !== false && $errors['warning_count'] > 0) || $time->getTimestamp() <= 0) {
		throw new AbilitiesError('INVALID_ARGUMENT', 'INVALID_ARGUMENTS');
	}

	return min($time->getTimestamp(), time());
}

/**
 * Read and summarise the data behind one graph.
 *
 * @param int      $user Cacti user ID.
 * @param stdClass $args Validated ability arguments.
 * @return array<string, mixed> Result in the shape of the output schema.
 * @throws AbilitiesError When the graph is not visible or RRDtool returns no data.
 */
function mcp_graph_data(int $user, stdClass $args) : array {
	global $config;

	$total = -1;
	$id    = (int) substr((string) $args->name, strlen('graphs/'));
	$end   = mcp_graph_end_time($args->endTime ?? null);
	$start = max(1, $end - (int) ($args->hours ?? MCP_GRAPH_HOURS_DEFAULT) * 3600);
	$rows  = get_allowed_graphs('', '', '', $total, $user, $id);

	if ($rows === false) {
		throw new RuntimeException('Graph query failed');
	}

	if ($rows === []) {
		throw new AbilitiesError('NOT_FOUND', 'GRAPH_NOT_FOUND');
	}
	$graph = reset($rows);
	$drawn = mcp_graph_series_count($id);

	include_once $config['library_path'] . '/rrd.php';

	mcp_graph_assert_size($id, $start, $end, $drawn);

	$ignored = [];
	$export  = rrdtool_function_xport($id, 0, ['graph_start' => $start, 'graph_end' => $end, 'export_csv' => true], $ignored, $user);
	$data    = is_array($export) ? array_values((array) ($export['data'] ?? [])) : [];
	$meta    = is_array($export) ? (array) ($export['meta'] ?? []) : [];
	$step    = max(1, (int) ($meta['step'] ?? 0));
	$times   = [];

	foreach ($data as $i => $row) {
		$times[] = (int) ($row['timestamp'] ?? (int) ($meta['start'] ?? $start) + $i * $step);
	}

	// The newest rows stay empty until their polls are in. They are not gaps.
	for ($i = count($data) - 1; $i >= 0 && $times[$i] > time() - $step && mcp_row_is_empty($data[$i]); $i--) {
		unset($data[$i], $times[$i]);
	}

	if ($data === []) {
		throw new AbilitiesError(
			'FAILED_PRECONDITION',
			'GRAPH_DATA_UNAVAILABLE',
			'RRDtool returned no data for this graph and time range. Its data sources may not have been polled yet, or it '
				. 'plots no series. On Cacti 1.2.31 an & or < in a series label also prevents the export.'
		);
	}
	$columns = (int) ($meta['columns'] ?? 0);
	$series  = [];

	for ($i = 1; $i <= min($columns, MCP_GRAPH_SERIES_MAX); $i++) {
		$name     = 'col' . $i;
		$label    = trim(mcp_capability_sanitize_untrusted_string((string) ($meta['legend'][$name] ?? ''), 'label'));
		$series[] = ['name' => $name, 'label' => $label === '' ? $name : $label]
			+ mcp_series_summary(mcp_export_column($data, $name), $times, (int) ($args->points ?? MCP_GRAPH_POINTS_DEFAULT));
	}

	return [
		'graph'         => 'graphs/' . $id,
		'title'         => mcp_capability_sanitize_untrusted_string((string) ($graph['title_cache'] ?? ''), 'title'),
		'device'        => mcp_reference($graph, 'host_id', 'devices'),
		'verticalLabel' => mcp_capability_sanitize_untrusted_string((string) ($meta['vertical_label'] ?? ''), 'verticalLabel'),
		'startTime'     => mcp_time($times[0]),
		'endTime'       => mcp_time($times[count($times) - 1]),
		'stepSeconds'   => $step,
		'series'        => $series,
		// Cacti exports neither LINE:STACK items nor, in newer releases, items with a VDEF.
		'omittedSeriesCount' => max(0, $drawn - $columns),
		'truncated'          => $columns > MCP_GRAPH_SERIES_MAX,
	];
}

/**
 * The number of series a graph draws.
 *
 * @param int $id Graph ID.
 * @return int Number of drawn graph items.
 */
function mcp_graph_series_count(int $id) : int {
	return (int) db_fetch_cell_prepared(
		'SELECT COUNT(*) FROM graph_templates_item WHERE local_graph_id = ? AND graph_type_id IN (' . implode(', ', MCP_GRAPH_SERIES_TYPES) . ')',
		[$id]
	);
}

/**
 * Refuse a time range whose export would not fit in memory. RRDtool returns the
 * finest archive that covers the range, and newer Cacti releases do not cap it.
 *
 * @param int $id     Graph ID.
 * @param int $start  Start of the range as a Unix time.
 * @param int $end    End of the range as a Unix time.
 * @param int $series Number of drawn series.
 * @return void
 * @throws AbilitiesError When the export would hold too many values.
 */
function mcp_graph_assert_size(int $id, int $start, int $end, int $series) : void {
	$archives = mcp_graph_archives($id);

	/* Without a readable file there is nothing to size, and the export reports that itself. Cacti
	 * 1.2.31 also cannot read a file whose path has a space, but it caps every export at 10000 rows. */
	if ($archives === []) {
		return;
	}
	// Each row also carries about two values' worth of its own overhead.
	$rows  = intdiv(MCP_GRAPH_VALUES_MAX, $series + 2);
	$fits  = fn (int $from) => intdiv($end - $from, mcp_graph_step($archives, $from)) <= $rows;
	$hours = intdiv($end - $start, 3600);

	if ($fits($start)) {
		return;
	}

	// A shorter range can fall into a finer archive, so look until the advice itself would be accepted.
	do {
		$hours = min($hours - 1, intdiv($rows * mcp_graph_step($archives, $end - $hours * 3600), 3600));
	} while ($hours > 0 && !$fits($end - $hours * 3600));

	throw new AbilitiesError(
		'OUT_OF_RANGE',
		'TIME_RANGE_TOO_LARGE',
		$hours > 0
			? "This range holds more detailed data than can be read at once. Ask for at most $hours hours."
			: 'This graph has too many series to read, even for one hour.'
	);
}

/**
 * The archives in the RRD files behind a graph. They are read from the files because a data
 * source profile can change after its files were made, and RRDtool counts an archive back from
 * the last update of the file, which can be long ago.
 *
 * @param int $id Graph ID.
 * @return list<array{source: int, seconds: int, start: int}> Data source, step, and oldest time of each archive.
 */
function mcp_graph_archives(int $id) : array {
	$sources = db_fetch_assoc_prepared(
		'SELECT DISTINCT dtr.local_data_id
			FROM graph_templates_item AS gti
			INNER JOIN data_template_rrd AS dtr ON dtr.id = gti.task_item_id
			WHERE gti.local_graph_id = ? AND dtr.local_data_id > 0',
		[$id]
	);

	if ($sources === false) {
		throw new RuntimeException('Data source query failed');
	}
	$archives = [];

	foreach ($sources as $source) {
		$info = rrdtool_function_info((int) $source['local_data_id']);

		foreach (is_array($info) ? (array) ($info['rra'] ?? []) : [] as $archive) {
			$seconds    = max(1, (int) ($info['step'] ?? 0) * (int) ($archive['pdp_per_row'] ?? 0));
			$last       = (int) ($info['last_update'] ?? 0);
			$archives[] = [
				'source'  => (int) $source['local_data_id'],
				'seconds' => $seconds,
				'start'   => $last - $last % $seconds - $seconds * (int) ($archive['rows'] ?? 0),
			];
		}
	}

	return $archives;
}

/**
 * The finest step at which RRDtool can export a range that begins at $start. It reads an
 * archive that reaches back far enough, or any archive when none does, and brings data
 * sources with different steps to their greatest common divisor.
 *
 * @param list<array{source: int, seconds: int, start: int}> $archives Archives from mcp_graph_archives().
 * @param int                                                $start    Start of the range as a Unix time.
 * @return int Step in seconds.
 */
function mcp_graph_step(array $archives, int $start) : int {
	$all      = [];
	$covering = [];

	foreach ($archives as $archive) {
		$all[$archive['source']][] = $archive['seconds'];

		if ($archive['start'] <= $start) {
			$covering[$archive['source']][] = $archive['seconds'];
		}
	}
	$step = 0;

	// RRDtool's choice also depends on the step it is asked for, so allow for every archive it could take.
	foreach (array_merge(...array_values($covering + $all)) as $seconds) {
		while ($seconds > 0) {
			[$step, $seconds] = [$seconds, $step % $seconds];
		}
	}

	return max(1, $step);
}

/**
 * Whether an export row has no value in any series.
 *
 * @param array<string, mixed> $row Export row.
 * @return bool True when the row holds no finite number besides its time.
 */
function mcp_row_is_empty(array $row) : bool {
	unset($row['timestamp']);

	foreach (array_keys($row) as $name) {
		if (mcp_export_column([$row], (string) $name)[0] !== null) {
			return false;
		}
	}

	return true;
}

/**
 * Summarise one series. Gaps count as gaps, never as zero.
 *
 * @param list<?float> $values One value per row, null for a gap.
 * @param list<int>    $times  Unix time of each row.
 * @param int          $points Most trend points to return.
 * @return array<string, mixed> Summary and trend.
 */
function mcp_series_summary(array $values, array $times, int $points) : array {
	$known = array_filter($values, fn (?float $value) => $value !== null);
	$at    = fn (int|string|null $row) => $row === null ? null : mcp_time($times[$row]);
	$trend = [];

	if ($known === []) {
		$minimum = $maximum = $latest = null;
	} else {
		$minimum = array_search(min($known), $known, true);
		$maximum = array_search(max($known), $known, true);
		$latest  = array_key_last($known);
	}

	if ($points > 0) {
		foreach (array_chunk($values, (int) ceil(count($values) / $points), true) as $chunk) {
			$trend[] = [
				'time'    => $at(array_key_first($chunk)),
				'average' => mcp_average(array_filter($chunk, fn (?float $value) => $value !== null)),
			];
		}
	}

	return [
		'minimum'     => $minimum === null ? null : $known[$minimum],
		'minimumTime' => $at($minimum),
		'maximum'     => $maximum === null ? null : $known[$maximum],
		'maximumTime' => $at($maximum),
		'average'     => mcp_average($known),
		'latest'      => $latest === null ? null : $known[$latest],
		'latestTime'  => $at($latest),
		'valueCount'  => count($known),
		'gapCount'    => count($values) - count($known),
		'points'      => $trend,
	];
}

/**
 * The mean of a list of numbers, or null for an empty list.
 *
 * @param array<int, float> $values Numbers.
 * @return ?float Mean.
 */
function mcp_average(array $values) : ?float {
	return $values === [] ? null : array_sum($values) / count($values);
}

/**
 * One column of an RRDtool export, with null where it holds no finite number.
 *
 * @param list<array<string, mixed>> $rows Export rows.
 * @param string                     $name Column name.
 * @return list<?float> One value per row.
 */
function mcp_export_column(array $rows, string $name) : array {
	return array_map(function (array $row) use ($name) : ?float {
		$value = $row[$name] ?? null;

		return is_numeric($value) && is_finite((float) $value) ? (float) $value : null;
	}, $rows);
}

/**
 * Collect the current problems the user may see.
 *
 * @param int $user  Cacti user ID.
 * @param int $limit Most entries in each list.
 * @return array<string, mixed> Result in the shape of the output schema.
 */
function mcp_problems(int $user, int $limit) : array {
	$partial = false;
	$checks  = [
		'devices'    => fn () => is_realm_allowed(MCP_BUILTIN_REALMS['cacti-list-devices'], $user) ? mcp_device_problems($user, $limit) : 'PERMISSION_DENIED',
		'pollers'    => fn () => is_realm_allowed(MCP_BUILTIN_REALMS['cacti-list-pollers'], $user) ? mcp_poller_problems($limit) : 'PERMISSION_DENIED',
		'thresholds' => function () use ($user, $limit, &$partial) : array|string {
			return mcp_threshold_problems($user, $limit, $partial);
		},
	];
	$lists      = [];
	$truncated  = [];
	$notChecked = [];

	foreach ($checks as $check => $run) {
		$found = $run();

		if (is_string($found)) {
			$notChecked[] = ['check' => $check, 'reason' => $found];
			$found        = [];
		}

		// Every check looks for one entry more than the limit; only the threshold check can stop early.
		if (count($found) > $limit || ($check === 'thresholds' && $partial)) {
			$truncated[] = $check;
		}
		$lists[$check] = array_slice($found, 0, $limit);
	}

	return ['checkTime' => mcp_time(time()), 'polling' => mcp_polling_state()]
		+ $lists
		+ ['truncated' => $truncated, 'notChecked' => $notChecked];
}

/**
 * Whether the main collector polls, and when it last started.
 *
 * @return array{enabled: bool, lastRunTime: ?string, late: bool}
 */
function mcp_polling_state() : array {
	$last     = (int) read_config_option('poller_lastrun_1', true);
	$interval = max(60, (int) read_config_option('poller_interval'), (int) read_config_option('cron_interval'));

	return [
		'enabled'     => read_config_option('poller_enabled') === 'on',
		'lastRunTime' => mcp_time($last),
		'late'        => time() - $last > 2 * $interval,
	];
}

/**
 * Permitted, enabled devices that are down, recovering, or in error, newest failure first.
 *
 * @param int $user  Cacti user ID.
 * @param int $limit Most entries wanted; one more is returned when there are more.
 * @return list<array<string, mixed>> Device problems.
 */
function mcp_device_problems(int $user, int $limit) : array {
	$total = -1;
	$rows  = get_allowed_devices(
		"IFNULL(h.disabled, '') <> 'on' AND h.status IN (1, 2, 4)",
		'h1.status_fail_date DESC, h1.id ASC',
		'0,' . ($limit + 1),
		$total,
		$user
	);

	if ($rows === false) {
		throw new RuntimeException('Device query failed');
	}
	$keys = array_flip(['name', 'displayName', 'hostname', 'state', 'site', 'lastError', 'failTime']);

	return array_map(fn (array $row) => array_replace($keys, array_intersect_key(mcp_device_resource($row), $keys)), array_values($rows));
}

/**
 * Enabled data collectors that report a fault or have stopped reporting.
 *
 * @param int $limit Most entries wanted; one more is returned when there are more.
 * @return list<array<string, mixed>> Collector problems.
 */
function mcp_poller_problems(int $limit) : array {
	$silent = 'IFNULL(UNIX_TIMESTAMP() - UNIX_TIMESTAMP(p.last_status), ' . PHP_INT_MAX . ') > ' . MCP_POLLER_SILENT_SECONDS;
	$rows   = mcp_query_page(
		"p.id, p.name, p.hostname, p.status, p.last_status, $silent AS silent",
		'poller AS p',
		"IFNULL(p.disabled, '') <> 'on' AND (p.status IN (3, 5, 6) OR (p.status <> 0 AND $silent))",
		'p.id ASC',
		['size' => $limit, 'offset' => 0],
		'Poller query failed'
	);
	$keys = array_flip(['name', 'displayName', 'hostname', 'state', 'lastStatusTime']);

	return array_map(function (array $row) use ($keys) : array {
		// The stored state stays at its last value when a collector goes silent; pollers.php shows Heartbeat.
		if ((int) $row['silent'] === 1) {
			$row['status'] = 6;
		}

		return array_replace($keys, array_intersect_key(mcp_poller_resource($row), $keys));
	}, $rows);
}

/**
 * Whether the user holds a realm that shows thresholds.
 *
 * @param int $user Cacti user ID.
 * @return bool True when the user may view thresholds.
 */
function mcp_thold_allowed(int $user) : bool {
	$realms = db_fetch_assoc_prepared(
		"SELECT id FROM plugin_realms WHERE plugin = ? AND (FIND_IN_SET(?, REPLACE(file, ' ', '')) OR FIND_IN_SET(?, REPLACE(file, ' ', '')))",
		['thold', 'thold_graph.php', 'thold.php']
	);

	foreach ($realms ?: [] as $realm) {
		// Cacti numbers a plugin realm 100 above its plugin_realms row.
		if (is_realm_allowed((int) $realm['id'] + 100, $user)) {
			return true;
		}
	}

	return false;
}

/**
 * Enabled thresholds in breach or waiting for acknowledgment, on graphs the user may see, newest change first.
 *
 * @param int  $user    Cacti user ID.
 * @param int  $limit   Most entries wanted; one more is returned when there are more.
 * @param bool $partial Set to true when the search stopped before the last threshold.
 * @return list<array<string, mixed>>|string Threshold problems, or the reason they were not checked.
 */
function mcp_threshold_problems(int $user, int $limit, bool &$partial) : array|string {
	if (!api_plugin_is_enabled('thold')) {
		return 'NOT_INSTALLED';
	}

	if (!mcp_thold_allowed($user)) {
		return 'PERMISSION_DENIED';
	}
	$found = [];

	for ($batch = 0; $batch < MCP_THRESHOLD_BATCHES; $batch++) {
		/* These are thold's own conditions for checking a threshold. It skips devices that are not
		 * up, so a breach there keeps its last state and says nothing about now. */
		$rows = mcp_query_page(
			'td.id, td.name_cache, td.local_graph_id, td.host_id, td.thold_type, td.lastread, td.lastchanged, td.acknowledgment, '
				. 'td.thold_alert, td.thold_hi, td.thold_low, td.thold_fail_count, td.thold_fail_trigger, '
				. 'td.thold_warning_hi, td.thold_warning_low, td.thold_warning_fail_count, td.thold_warning_fail_trigger, '
				. 'td.time_hi, td.time_low, td.time_fail_trigger, td.time_warning_hi, td.time_warning_low, td.time_warning_fail_trigger, '
				. 'td.bl_alert, td.bl_fail_count, td.bl_fail_trigger',
			'thold_data AS td INNER JOIN host AS h ON h.id = td.host_id',
			"h.status = 3 AND IFNULL(h.disabled, '') <> 'on' AND h.deleted = '' "
				. "AND td.thold_per_enabled = 'on' AND (td.thold_template_id = 0 OR td.template_enabled <> 'on' OR td.thold_enabled = 'on') "
				. "AND (td.acknowledgment = 'on' OR (CASE td.thold_type WHEN 1 THEN td.bl_alert ELSE td.thold_alert END) <> 0)",
			'td.lastchanged DESC, td.id ASC',
			['size' => MCP_THRESHOLD_BATCH - 1, 'offset' => $batch * MCP_THRESHOLD_BATCH],
			'Threshold query failed'
		);
		$visible = mcp_visible_graph_ids($user, array_column($rows, 'local_graph_id'));

		foreach ($rows as $row) {
			if (!isset($visible[(int) $row['local_graph_id']])) {
				continue;
			}
			$found[] = mcp_threshold_problem($row);

			if (count($found) > $limit) {
				return $found;
			}
		}

		if (count($rows) < MCP_THRESHOLD_BATCH) {
			return $found;
		}
	}
	$partial = true;

	return $found;
}

/**
 * The graphs out of $ids that the user may see.
 *
 * @param int         $user Cacti user ID.
 * @param list<mixed> $ids  Graph IDs.
 * @return array<int, true> Visible graph IDs as keys.
 */
function mcp_visible_graph_ids(int $user, array $ids) : array {
	$ids = array_filter(array_unique(array_map('intval', $ids)));

	if ($ids === []) {
		return [];
	}
	$total = -1;
	$rows  = get_allowed_graphs('gl.id IN (' . implode(', ', $ids) . ')', '', '', $total, $user);

	if ($rows === false) {
		throw new RuntimeException('Graph query failed');
	}

	return array_fill_keys(array_map('intval', array_column($rows, 'local_graph_id')), true);
}

/**
 * Project a threshold row, graded as on thold's own pages.
 *
 * @param array<string, mixed> $row Row of thold_data.
 * @return array<string, mixed> Threshold problem.
 */
function mcp_threshold_problem(array $row) : array {
	$type     = (int) $row['thold_type'];
	$baseline = $type === 1;
	$prefix   = $type === 2 ? 'time' : 'thold';
	$state    = (int) $row[$baseline ? 'bl_alert' : 'thold_alert'];
	$isSet    = fn (string $limit) => (string) $row[$prefix . $limit . '_hi'] !== '' || (string) $row[$prefix . $limit . '_low'] !== '';
	$reached  = fn (string $count, string $trigger) => (int) $row[$count] >= (int) $row[$trigger];
	$value    = fn (string $column) => (string) $row[$column] === ''
		? null
		: mcp_capability_sanitize_untrusted_string((string) $row[$column], $column);

	if ($state === 0) {
		$severity = 'ACKNOWLEDGMENT_REQUIRED';
	} elseif ($baseline) {
		$severity = $reached('bl_fail_count', 'bl_fail_trigger') ? 'ALERT' : 'PENDING';
	} elseif ($isSet('') && $reached('thold_fail_count', $prefix . '_fail_trigger')) {
		$severity = 'ALERT';
	} elseif ($isSet('_warning') && $reached('thold_warning_fail_count', $prefix . '_warning_fail_trigger')) {
		$severity = 'WARNING';
	} else {
		$severity = 'PENDING';
	}
	// A warning is measured against the warning limits.
	$limits = $prefix . ($severity === 'WARNING' ? '_warning' : '');

	return [
		'name'         => 'thresholds/' . (int) $row['id'],
		'displayName'  => mcp_capability_sanitize_untrusted_string((string) $row['name_cache'], 'displayName'),
		'severity'     => $severity,
		'direction'    => [1 => 'LOW', 2 => 'HIGH'][$state] ?? null,
		'graph'        => mcp_reference($row, 'local_graph_id', 'graphs'),
		'device'       => mcp_reference($row, 'host_id', 'devices'),
		'currentValue' => $value('lastread'),
		'highLimit'    => $baseline ? null : $value($limits . '_hi'),
		'lowLimit'     => $baseline ? null : $value($limits . '_low'),
		'changeTime'   => mcp_time($row['lastchanged']),
	];
}
