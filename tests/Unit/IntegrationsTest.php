<?php
/* SPDX-FileCopyrightText: 2026 Thomas Vincent
 * SPDX-License-Identifier: GPL-2.0-or-later */

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

function registerHyphenatedAbility(\AbilitiesRegistrar $registrar) : void {
	$registrar->register('site-tools-list-items', [
		'label' => 'List site items', 'description' => '', 'category' => 'inventory',
		'input_schema' => mcp_object_schema([]), 'output_schema' => mcp_object_schema([]),
		'annotations' => ['readOnly' => true, 'destructive' => false, 'idempotent' => true],
		'permission' => static fn (int $user) => $user === 1, 'execute' => static fn () => [],
	]);
}

final class IntegrationsTest extends TestCase {
	protected function setUp() : void {
		date_default_timezone_set('UTC');
		mcp_unit_reset_state();
		$GLOBALS['config'] = ['cacti_version' => '1.2.31', 'base_path' => '/tmp'];
	}

	public function testInstallRegistersAllFourDecoupledIntegrationHooks() : void {
		$GLOBALS['mcp_unit_state']['callbacks']['db_fetch_cell_prepared'] = fn (string $sql, array $params) => 9;

		plugin_mcp_install();
		$hooks = $GLOBALS['mcp_unit_state']['hooks'];

		$this->assertContains(['mcp', 'casc_register_providers', 'mcp_casc_register_providers', 'setup.php'], $hooks);
		$this->assertContains(['mcp', 'doctor_register_checks', 'mcp_doctor_register_checks', 'setup.php'], $hooks);
		$this->assertContains(['mcp', 'doctor_register_debug_info', 'mcp_doctor_register_debug_info', 'setup.php'], $hooks);
		$this->assertContains(['mcp', 'api_register_resources', 'mcp_api_register_resources', 'setup.php'], $hooks);
	}

	public function testStaticSchemaYamlSeparatesConfigFromRuntimeState() : void {
		$path = dirname(__DIR__, 2) . '/schema/mcp.schema.yaml';
		$this->assertFileExists($path);
		$content = (string) file_get_contents($path);

		$this->assertStringContainsString('SPDX-License-Identifier: GPL-2.0-or-later', $content);
		$this->assertStringContainsString('config:', $content);
		$this->assertStringContainsString('mcp_public_url:', $content);
		$this->assertStringContainsString('state:', $content);
		$this->assertStringContainsString('reconciledByCasc: false', $content);
		$this->assertStringContainsString('plugin_mcp_token:', $content);
		$this->assertStringContainsString('plugin_mcp_audit:', $content);
		$this->assertStringContainsString('plugin_mcp_ability:', $content);
		$this->assertStringNotContainsString('ability_enablement_policy:', $content);
	}

	public function testUpgradeMigratesMissingHooksIdempotentlyAndPreservesEnabledStatus() : void {
		// Existing enabled installation with only the original 3 hooks registered.
		$existingHooks = [
			'config_settings:mcp_config_settings'         => 1,
			'config_arrays:mcp_config_arrays'             => 1,
			'draw_navigation_text:mcp_draw_navigation_text' => 0,
		];
		$pluginStatus = 1;

		$GLOBALS['mcp_unit_state']['callbacks']['db_fetch_cell_prepared'] = function (string $sql, array $params) use (&$existingHooks, &$pluginStatus) {
			if (str_contains($sql, 'FROM plugin_config')) {
				return $pluginStatus;
			}

			if (str_contains($sql, 'FROM plugin_hooks')) {
				$this->assertStringContainsString('`function` = ?', $sql);
				$key = $params[1] . ':' . $params[2];

				return array_key_exists($key, $existingHooks) ? 1 : false;
			}

			return false;
		};
		$GLOBALS['mcp_unit_state']['callbacks']['api_plugin_register_hook'] = function (string $plugin, string $hook, string $function, string $file, bool $enable) use (&$existingHooks) : void {
			$existingHooks[$hook . ':' . $function] = $enable ? 1 : 0;
		};

		$this->assertTrue(plugin_mcp_upgrade());
		$this->assertCount(4, $GLOBALS['mcp_unit_state']['hooks_enabled']);

		foreach ($GLOBALS['mcp_unit_state']['hooks_enabled'] as $entry) {
			$this->assertTrue($entry[4], 'New hooks on enabled plugin must be registered enabled');
		}
		// Existing hook's disabled status was preserved untouched.
		$this->assertSame(0, $existingHooks['draw_navigation_text:mcp_draw_navigation_text']);

		// Second call is an idempotent no-op.
		$GLOBALS['mcp_unit_state']['hooks_enabled'] = [];
		$this->assertFalse(plugin_mcp_upgrade());
		$this->assertSame([], $GLOBALS['mcp_unit_state']['hooks_enabled']);

		// Disabled plugin registers missing hooks disabled.
		$existingHooks = ['config_settings:mcp_config_settings' => 0];
		$pluginStatus  = 0;
		$this->assertTrue(plugin_mcp_upgrade());
		$this->assertCount(6, $GLOBALS['mcp_unit_state']['hooks_enabled']);

		foreach ($GLOBALS['mcp_unit_state']['hooks_enabled'] as $entry) {
			$this->assertFalse($entry[4], 'New hooks on disabled plugin must be registered disabled');
		}
	}

	public function testCascProviderDescriptorExportValidatePlanAndApply() : void {
		$recorded  = [];
		$registrar = new class($recorded) {
			/** @param array<int, array<string, mixed>> $recorded */
			public function __construct(public array &$recorded) {
			}

			/** @param array<string, mixed> $descriptor */
			public function register(array $descriptor) : void {
				$this->recorded[] = $descriptor;
			}
		};

		$descriptor = mcp_casc_register_providers($registrar);
		$this->assertSame('mcp', $descriptor['slug']);
		$this->assertSame('1.0', $descriptor['schemaVersion']);
		$this->assertSame('mcp_casc_export', $descriptor['export']);
		$this->assertSame('mcp_casc_validate', $descriptor['validate']);
		$this->assertSame('mcp_casc_plan', $descriptor['plan']);
		$this->assertSame('mcp_casc_apply', $descriptor['apply']);
		$this->assertSame('mcp_casc_describe_schema', $descriptor['describeSchema']);
		$this->assertIsArray($descriptor['schema']);
		$this->assertCount(1, $recorded);
		$this->assertFalse($descriptor['schema']['state']['reconciled']);

		// Export returns config only and never tokens or hashes.
		$GLOBALS['mcp_unit_state']['settings']['mcp_public_url'] = 'HTTPS://Cacti.Example.com/cacti/';
		$exported = mcp_casc_export();
		$this->assertSame([
			'schemaVersion' => '1.0',
			'config'        => ['mcp_public_url' => 'https://cacti.example.com/cacti'],
		], $exported);
		$this->assertStringNotContainsString('token', strtolower((string) json_encode($exported)));

		// Validate accepts valid HTTPS and loopback HTTP, rejects plain HTTP, state/tokens, unknown keys, and >255 chars.
		$this->assertSame([], mcp_casc_validate(['schemaVersion' => '1.0', 'config' => ['mcp_public_url' => 'https://cacti.example.com/cacti']]));
		$this->assertSame([], mcp_casc_validate(['config' => ['mcp_public_url' => 'http://localhost:8080/cacti']]));
		$this->assertSame([], mcp_casc_validate(['config' => ['mcp_public_url' => '']]));
		$this->assertNotSame([], mcp_casc_validate(['config' => ['mcp_public_url' => 'http://cacti.example.com']]));
		$this->assertNotSame([], mcp_casc_validate(['config' => ['mcp_public_url' => 'https://example.com/' . str_repeat('a', 250)]]));
		$this->assertNotSame([], mcp_casc_validate(['config' => ['mcp_public_url' => 123]]));
		$this->assertNotSame([], mcp_casc_validate(['config' => ['unknown_key' => 'x']]));
		$this->assertNotSame([], mcp_casc_validate(['schemaVersion' => '2.0', 'config' => []]));
		$this->assertNotSame([], mcp_casc_validate(['config' => 'not-an-array']));
		$this->assertNotSame([], mcp_casc_validate(['state' => ['plugin_mcp_token' => []], 'config' => []]));
		$this->assertNotSame([], mcp_casc_validate(['tokens' => ['cmcp_pat_' . str_repeat('a', 64)]]));

		// Plan detects drift and dryRun does not write.
		$plan = mcp_casc_plan(['config' => ['mcp_public_url' => 'https://new.example.com/cacti/']]);
		$this->assertCount(1, $plan);
		$this->assertSame('update', $plan[0]['operation']);
		$this->assertSame('mcp_public_url', $plan[0]['key']);
		$this->assertSame('https://cacti.example.com/cacti', $plan[0]['before']);
		$this->assertSame('https://new.example.com/cacti', $plan[0]['after']);

		$dry = mcp_casc_apply(['config' => ['mcp_public_url' => 'https://new.example.com/cacti/']], '', ['dryRun' => true]);
		$this->assertTrue($dry['ok']);
		$this->assertFalse($dry['applied']);
		$this->assertTrue($dry['dryRun']);
		$this->assertSame('HTTPS://Cacti.Example.com/cacti/', $GLOBALS['mcp_unit_state']['settings']['mcp_public_url']);

		// Apply persists normalized URL.
		$applied = mcp_casc_apply(['config' => ['mcp_public_url' => 'https://new.example.com/cacti/']], 'planhash', []);
		$this->assertTrue($applied['ok']);
		$this->assertTrue($applied['applied']);
		$this->assertSame('https://new.example.com/cacti', $GLOBALS['mcp_unit_state']['settings']['mcp_public_url']);

		// Re-applying same config is a clean no-op.
		$noop = mcp_casc_apply(['config' => ['mcp_public_url' => 'https://new.example.com/cacti']]);
		$this->assertTrue($noop['ok']);
		$this->assertTrue($noop['applied']);
		$this->assertSame([], $noop['changes']);

		// Invalid desired config fails plan and apply cleanly.
		$badPlan  = mcp_casc_plan(['config' => ['mcp_public_url' => 'http://insecure.example']]);
		$badApply = mcp_casc_apply(['config' => ['mcp_public_url' => 'http://insecure.example']]);
		$this->assertCount(1, $badPlan);
		$this->assertSame('error', $badPlan[0]['operation']);
		$this->assertFalse($badApply['ok']);
		$this->assertFalse($badApply['applied']);
		$this->assertNotEmpty($badApply['errors']);

		// Persisted invalid URL (normalized export is "") is still detected and cleared when desired is "".
		$GLOBALS['mcp_unit_state']['settings']['mcp_public_url'] = 'http://cacti.example.com';
		$clearPlan = mcp_casc_plan(['config' => ['mcp_public_url' => '']]);
		$this->assertCount(1, $clearPlan);
		$this->assertSame('http://cacti.example.com', $clearPlan[0]['before']);
		$this->assertSame('', $clearPlan[0]['after']);

		$cleared = mcp_casc_apply(['config' => ['mcp_public_url' => '']]);
		$this->assertTrue($cleared['ok']);
		$this->assertTrue($cleared['applied']);
		$this->assertSame('', $GLOBALS['mcp_unit_state']['settings']['mcp_public_url']);

		// Already empty setting remains a clean no-op when desired is "".
		$emptyNoop = mcp_casc_plan(['config' => ['mcp_public_url' => '']]);
		$this->assertSame([], $emptyNoop);

		// Silent persistence failure in void set_config_option() is caught by readback verification.
		$GLOBALS['mcp_unit_state']['callbacks']['set_config_option'] = function (string $name, mixed $value) : void {
			// Simulate SQL failure where set_config_option() returns void without persisting.
		};
		$failedPersist = mcp_casc_apply(['config' => ['mcp_public_url' => 'https://failed.example.com/cacti']]);
		$this->assertFalse($failedPersist['ok']);
		$this->assertFalse($failedPersist['applied']);
		$this->assertSame(['Failed to persist mcp_public_url setting.'], $failedPersist['errors']);
		unset($GLOBALS['mcp_unit_state']['callbacks']['set_config_option']);
	}

	public function testDoctorChecksSupportListAndRunModesWithZeroSecretLeakage() : void {
		$expectedKeys = ['id', 'plugin', 'category', 'title', 'status', 'message', 'details', 'remediation'];

		// mode=list returns info status for all checks.
		$listed = mcp_doctor_register_checks(['mode' => 'list']);
		$this->assertCount(3, $listed);

		foreach ($listed as $check) {
			$this->assertSame($expectedKeys, array_keys($check));
			$this->assertSame('mcp', $check['plugin']);
			$this->assertStringStartsWith('mcp.', $check['id']);
			$this->assertSame('info', $check['status']);
		}

		// mode=run healthy state.
		$GLOBALS['mcp_unit_state']['settings']['mcp_public_url'] = 'https://cacti.example.com/cacti';
		$GLOBALS['mcp_unit_state']['tables'] = [
			'plugin_mcp_token'   => true,
			'plugin_mcp_audit'   => true,
			'plugin_mcp_ability' => true,
		];
		$GLOBALS['mcp_unit_state']['callbacks']['db_fetch_row_prepared'] = fn (string $sql, array $params) => [
			'total_count'             => '3',
			'active_count'            => '2',
			'expired_unrevoked_count' => '0',
			'revoked_count'           => '1',
		];

		$okChecks = mcp_doctor_register_checks(['mode' => 'run']);
		$byId     = array_column($okChecks, null, 'id');
		$this->assertSame('ok', $byId['mcp.public_url']['status']);
		$this->assertSame('ok', $byId['mcp.schema_tables']['status']);
		$this->assertSame('ok', $byId['mcp.tokens_health']['status']);

		// Ensure no secret hashes or tokens appear anywhere in doctor check output.
		$encoded = (string) json_encode($okChecks);
		$this->assertStringNotContainsString('cmcp_pat_', $encoded);
		$this->assertStringNotContainsString('token_hash', $encoded);

		// mode=run warning states (unset URL + expired unrevoked tokens).
		$GLOBALS['mcp_unit_state']['settings']['mcp_public_url'] = '';
		$GLOBALS['mcp_unit_state']['callbacks']['db_fetch_row_prepared'] = fn (string $sql, array $params) => [
			'total_count'             => '4',
			'active_count'            => '1',
			'expired_unrevoked_count' => '2',
			'revoked_count'           => '1',
		];
		$warnById = array_column(mcp_doctor_register_checks(['mode' => 'run']), null, 'id');
		$this->assertSame('warn', $warnById['mcp.public_url']['status']);
		$this->assertSame('warn', $warnById['mcp.tokens_health']['status']);

		// mode=run failure states (invalid non-HTTPS URL, missing tables, failed token query).
		$GLOBALS['mcp_unit_state']['settings']['mcp_public_url'] = 'http://public.example.com';
		$GLOBALS['mcp_unit_state']['tables'] = ['plugin_mcp_audit' => true];
		$failById = array_column(mcp_doctor_register_checks(['mode' => 'run']), null, 'id');
		$this->assertSame('fail', $failById['mcp.public_url']['status']);
		$this->assertSame('fail', $failById['mcp.schema_tables']['status']);
		$this->assertSame('fail', $failById['mcp.tokens_health']['status']);

		// Table present but query fails -> fail.
		$GLOBALS['mcp_unit_state']['tables']['plugin_mcp_token'] = true;
		$GLOBALS['mcp_unit_state']['callbacks']['db_fetch_row_prepared'] = fn (string $sql, array $params) => false;
		$queryFailById = array_column(mcp_doctor_register_checks(['mode' => 'run']), null, 'id');
		$this->assertSame('fail', $queryFailById['mcp.tokens_health']['status']);
	}

	public function testDoctorDebugInfoReturnsSiteHealthSectionWithoutSecrets() : void {
		$GLOBALS['mcp_unit_state']['settings']['mcp_public_url'] = 'https://cacti.example.com/cacti';
		$GLOBALS['mcp_unit_state']['tables'] = [
			'plugin_mcp_token'   => true,
			'plugin_mcp_audit'   => true,
			'plugin_mcp_ability' => true,
		];

		$sections = mcp_doctor_register_debug_info();
		$this->assertCount(1, $sections);

		$section = $sections[0];
		$this->assertSame('mcp.runtime', $section['id']);
		$this->assertSame('mcp', $section['plugin']);
		$this->assertSame('MCP Runtime', $section['label']);
		$this->assertFalse($section['private']);

		$fields = $section['fields'];
		$this->assertSame(
			['version', 'php_version', 'public_url_configured', 'schema_tables_present', 'registered_abilities_count'],
			array_keys($fields)
		);
		$this->assertSame(plugin_mcp_version()['version'], $fields['version']['value']);
		$this->assertSame(PHP_VERSION, $fields['php_version']['value']);
		$this->assertTrue($fields['public_url_configured']['value']);
		$this->assertTrue($fields['schema_tables_present']['value']);
		$this->assertSame(9, $fields['registered_abilities_count']['value']);

		$encoded = (string) json_encode($sections);
		$this->assertStringNotContainsString('cmcp_pat_', $encoded);
		$this->assertStringNotContainsString('token_hash', $encoded);
	}

	public function testApiRegisterResourcesAppendsMcpDescriptorsReferencingSchema() : void {
		$existing = [['plugin' => 'other', 'collection' => 'otherItems']];
		$result   = mcp_api_register_resources($existing);

		$this->assertCount(2, $result);
		$this->assertSame('otherItems', $result[0]['collection']);

		$descriptor = $result[1];
		$this->assertSame('mcp', $descriptor['plugin']);
		$this->assertSame('mcpAbilities', $descriptor['collection']);
		$this->assertMatchesRegularExpression('/^[a-z][A-Za-z0-9]{2,63}$/', $descriptor['collection']);
		$this->assertSame('mcpAbility', $descriptor['singleton']);
		$this->assertSame('mcp.php', $descriptor['realm_read']);
		$this->assertSame('schema/mcp.schema.yaml', $descriptor['schema']);
		$this->assertIsCallable($descriptor['handlers']['list']);
		$this->assertIsCallable($descriptor['handlers']['get']);

		$GLOBALS['mcp_unit_state']['settings']['auth_method'] = '1';
		$GLOBALS['mcp_unit_state']['callbacks']['db_fetch_cell_prepared'] = fn () => 25;
		$GLOBALS['mcp_unit_state']['realms'] = [1 => [125, 15], 2 => [125, 3], 3 => [15]];
		$GLOBALS['mcp_unit_state']['callbacks']['db_fetch_assoc_prepared'] = static function (string $sql) : array {
			if (str_contains($sql, 'FROM plugin_hooks')) {
				return [['name' => 'site-tools', 'file' => 'setup.php', 'function' => __NAMESPACE__ . '\\registerHyphenatedAbility']];
			}
			return str_contains($sql, 'FROM plugin_mcp_ability') ? [['id' => 'site-tools-list-items', 'exposed' => '1']] : [];
		};
		mcp_exposure_map(true);
		$this->assertSame([], ($descriptor['handlers']['list'])([]));
		$this->assertSame([], ($descriptor['handlers']['list'])(['user_id' => 3]));
		$this->assertNull(($descriptor['handlers']['get'])('cacti-get-system-info', ['user_id' => 2]));
		$listed = ($descriptor['handlers']['list'])(['user_id' => 1]);
		$this->assertNotEmpty($listed);
		$this->assertSame('site-tools', array_column($listed, 'namespace', 'id')['site-tools-list-items']);
		$ids = array_column($listed, 'id');
		$this->assertContains('cacti-get-system-info', $ids);

		$found = ($descriptor['handlers']['get'])('cacti-get-system-info', ['user_id' => 1]);
		$this->assertIsArray($found);
		$this->assertSame('cacti-get-system-info', $found['id']);
		$this->assertSame('mcpAbilities/cacti-get-system-info', $found['name']);

		$this->assertNull(($descriptor['handlers']['get'])('does-not-exist', ['user_id' => 1]));
		$this->assertNull(($descriptor['handlers']['get'])('', ['user_id' => 1]));
	}
}
