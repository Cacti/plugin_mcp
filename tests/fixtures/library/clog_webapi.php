<?php
/* SPDX-FileCopyrightText: 2026 Thomas Vincent
 * SPDX-License-Identifier: GPL-2.0-or-later */

/* The two functions of Cacti 1.2.x lib/clog_webapi.php that replace references with names. */

function clog_get_regex_array() {
	return [1 => ['name' => 'Device', 'regex' => '( Device\[)([, \d]+)(\])', 'func' => 'clog_regex_device'], 'complete' => '~(( Device\[)([, \d]+)(\]))~'];
}

function clog_regex_parser($matches) {
	return str_replace('12', 'Edge Router', $matches[0]);
}
