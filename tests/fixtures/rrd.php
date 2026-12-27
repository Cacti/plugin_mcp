<?php
/* SPDX-FileCopyrightText: 2026 Thomas Vincent
 * SPDX-License-Identifier: GPL-2.0-or-later */

/* Stands in for Cacti's lib/rrd.php: records the call and returns the prepared export. */

function rrdtool_function_xport(int $local_graph_id, int $rra_id, array $xport_data_array, array &$xport_meta, int $user = 0) : mixed {
	$GLOBALS['mcp_unit_xport_call'] = ['graph' => $local_graph_id, 'rra' => $rra_id, 'user' => $user, 'options' => $xport_data_array];

	return $GLOBALS['mcp_unit_xport'];
}
