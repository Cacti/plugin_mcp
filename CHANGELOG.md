<!--
SPDX-FileCopyrightText: 2026 The Cacti Group
SPDX-License-Identifier: GPL-2.0-or-later
-->

## ChangeLog

--- develop ---

* feature#28: Add tools that summarise the data behind a graph and list current problems
* feature#30: Add read-only tools for incident timelines, monitoring coverage, graph comparisons and capacity forecasts
* issue#36: Refuse the tokens of a locked account, including one locked by failed sign-ins until its Auto Unlock time has passed, and do not create tokens for it
* issue#36: Apply the Log Viewer Exclusion Regex to the log tool for users without log administration
* issue#38: Point the installation instructions at the v0.1.1 archive, checksum and Git tag

--- 0.1.1 ---

* issue#17: Point the plugin homepage and the translation catalogs' bug reports at the Cacti repository
* issue#22: Recognize the plugin's registered hooks on MySQL 8, so upgrading a current installation no longer logs failed hook lookups or reports changes
