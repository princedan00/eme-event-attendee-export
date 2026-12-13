<?php
/**
 * Unit tests for EMEA_Cleanup pure logic (settings sanitization & cutoff calculation).
 */

use PHPUnit\Framework\TestCase;

final class CleanupTest extends TestCase {

	public function test_sanitize_settings_defaults_and_bounds() {
		$defaults = EMEA_Cleanup::sanitize_settings( array() );
		$this->assertFalse( $defaults['enabled'] );
		$this->assertSame( 3, $defaults['retention_value'] );
		$this->assertSame( 'months', $defaults['retention_unit'] );
		$this->assertFalse( $defaults['delete_people'] );
		$this->assertFalse( $defaults['retain_summary'] );

		$clamped_months = EMEA_Cleanup::sanitize_settings(
			array(
				'enabled'         => 1,
				'retention_value' => 500,
				'retention_unit'  => 'months',
				'delete_people'   => 1,
				'retain_summary'  => 1,
			)
		);
		$this->assertTrue( $clamped_months['enabled'] );
		$this->assertSame( 120, $clamped_months['retention_value'] );
		$this->assertSame( 'months', $clamped_months['retention_unit'] );
		$this->assertTrue( $clamped_months['delete_people'] );
		$this->assertTrue( $clamped_months['retain_summary'] );

		$clamped_days = EMEA_Cleanup::sanitize_settings(
			array(
				'retention_value' => 0,
				'retention_unit'  => 'days',
			)
		);
		$this->assertSame( 1, $clamped_days['retention_value'] );
		$this->assertSame( 'days', $clamped_days['retention_unit'] );

		$invalid_unit = EMEA_Cleanup::sanitize_settings(
			array(
				'retention_value' => 6,
				'retention_unit'  => 'years',
			)
		);
		$this->assertSame( 'months', $invalid_unit['retention_unit'] );
	}

	public function test_calculate_cutoff_months_and_days() {
		$this->assertSame(
			'2026-09-11 13:00:00',
			EMEA_Cleanup::calculate_cutoff( 3, 'months', '2026-12-11 13:00:00' )
		);
		$this->assertSame(
			'2026-11-11 13:00:00',
			EMEA_Cleanup::calculate_cutoff( 30, 'days', '2026-12-11 13:00:00' )
		);
	}
}
