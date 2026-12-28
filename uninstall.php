<?php
/**
 * Anchor Tools — uninstall cleanup.
 *
 * WordPress loads this file on plugin DELETION (not deactivation), with no
 * plugin code loaded — so everything here uses literal table/option/hook
 * names rather than class constants.
 *
 * Structure: one clearly-bounded section per module that owns persistent
 * artifacts (custom tables, options, cron events). Modules that only store
 * post types / post meta are intentionally left alone — deleting a site's
 * content on uninstall is more destructive than leaving it. When a new
 * module grows persistent artifacts, add a section for it here.
 *
 * @package Anchor_Tools
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

// Library module (anchor-library): deliberately NOT cleaned up here. Its tables, options and storage are shared
// with the Anchor Private File Manager plugin; dropping them on uninstall would be data loss for that plugin too.

/*
 * ── Anchor Compliance ────────────────────────────────────────────────────
 * A privacy module must not leave privacy data behind: the consent audit
 * log (salted IP/UA hashes) and the DSAR request table (names + emails =
 * PII) are dropped outright, along with the module's options, cron events,
 * and cached transients.
 *
 * Mirrors Anchor_Compliance_Module::cron_hooks() and the modules' const
 * names — keep in sync with:
 *   anchor-compliance/includes/class-consent-log.php (table, DB option, cron)
 *   anchor-compliance/includes/class-dsar.php        (table, DB option)
 *   anchor-compliance/includes/class-settings.php    (EXPORT_AUDIT_OPTION)
 *   anchor-compliance/anchor-compliance.php          (OPTION_KEY, cron_hooks())
 */

// Custom tables.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}anchor_consent_log" );      // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}anchor_privacy_requests" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

// Options.
delete_option( 'anchor_compliance_options' );
delete_option( 'anchor_compliance_log_db_version' );
delete_option( 'anchor_compliance_dsar_db_version' );
delete_option( 'anchor_compliance_export_audit' ); // D028 consent-log export audit trail.

// Cron events. (The DSAR purge shares this daily hook — one clear covers both.)
wp_clear_scheduled_hook( 'anchor_compliance_purge_log' );

// Transients (geo lookup cache, consent-POST dedupe, DSAR rate limits) all
// share the anchor_cmp_ prefix. They expire on their own, but a clean
// uninstall should not rely on that.
$wpdb->query(
	"DELETE FROM {$wpdb->options}
	 WHERE option_name LIKE '\_transient\_anchor\_cmp\_%'
	    OR option_name LIKE '\_transient\_timeout\_anchor\_cmp\_%'"
); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

/*
 * -- Anchor Courses ------------------------------------------------------
 * Learner history (enrolments, progress, quiz attempts, CE credits,
 * certificates) is the site's record of what people earned. It is NOT dropped
 * by default, even on delete - brief rule 9 and design spec section 4. A site
 * that genuinely wants it gone sets the opt-in flag first:
 *
 *   update_option( 'anchor_courses_delete_data_on_uninstall', 1, false );
 *
 * Options, the minted capabilities, every anchor_course_* role and the
 * _anchor_course_grants user meta go with the tables, never before them.
 */
if ( get_option( 'anchor_courses_delete_data_on_uninstall' ) ) {
	require_once __DIR__ . '/anchor-courses/uninstall-tables.php';
	anchor_courses_drop_tables( $wpdb );

	delete_option( 'anchor_courses_db_version' );
	delete_option( 'anchor_courses_delete_data_on_uninstall' );
	// The /certificate/{token}/ rewrite's self-healing flush marker (Task 30).
	delete_option( 'anchor_courses_rewrite_version' );

	// The eight minted capabilities live in wp_user_roles; strip them from
	// every role. Literal names: no plugin classes are loaded here.
	$anchor_courses_caps = array(
		'manage_anchor_courses', 'edit_anchor_courses', 'edit_anchor_lessons',
		'edit_anchor_quizzes', 'view_anchor_course_reports', 'manage_anchor_enrollments',
		'manage_anchor_credits', 'manage_anchor_certificates',
	);
	$anchor_courses_roles = wp_roles();
	foreach ( array_keys( $anchor_courses_roles->roles ) as $anchor_courses_role_slug ) {
		$anchor_courses_role = get_role( $anchor_courses_role_slug );
		if ( ! $anchor_courses_role instanceof WP_Role ) {
			continue;
		}
		foreach ( $anchor_courses_caps as $anchor_courses_cap ) {
			$anchor_courses_role->remove_cap( $anchor_courses_cap );
		}
	}

	// Every minted course role - access `anchor_course_{id}` and completion
	// `anchor_course_{id}_completed` - and the per-user grants map
	// (Support\Roles::GRANTS_META). Literal pattern and key: no plugin
	// classes are loaded here. remove_role() strips the definition; users
	// who held one simply stop matching it.
	foreach ( array_keys( wp_roles()->roles ) as $anchor_courses_role_slug ) {
		if ( preg_match( '/^anchor_course_\d+(?:_completed)?$/', (string) $anchor_courses_role_slug ) ) {
			remove_role( (string) $anchor_courses_role_slug );
		}
	}
	delete_metadata( 'user', 0, '_anchor_course_grants', '', true );

	// Daily expiry sweep (Task 14).
	wp_clear_scheduled_hook( 'anchor_courses_expire_sweep' );
}

/*
 * -- Anchor Announcements -------------------------------------------------
 * The queue tick is always unscheduled. The send history and, above all, the
 * unsubscribe list are a record of who asked not to be emailed, so - like
 * Courses - they are NOT dropped by default, even on delete. A site that
 * genuinely wants them gone sets the opt-in flag first:
 *
 *   update_option( 'anchor_announcements_delete_data_on_uninstall', 1, false );
 *
 * Literal names: no plugin classes are loaded here. Mirrors
 * anchor-announcements/src/Database/Migrations.php (tables, caps, db option),
 * Support\Settings and Sending\Queue (options, hook).
 */
wp_clear_scheduled_hook( 'anchor_announcements_tick' );

if ( get_option( 'anchor_announcements_delete_data_on_uninstall' ) ) {
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}anchor_announce_sends" );        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}anchor_announce_events" );       // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}anchor_announce_suppressions" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

	delete_option( 'anchor_announcements_settings' );
	delete_option( 'anchor_announcements_db_version' );
	delete_option( 'anchor_announcements_last_tick' );
	delete_option( 'anchor_announcements_delete_data_on_uninstall' );
	delete_transient( 'anchor_announcements_heal' );

	foreach ( array_keys( wp_roles()->roles ) as $anchor_announcements_role_slug ) {
		$anchor_announcements_role = get_role( $anchor_announcements_role_slug );
		if ( $anchor_announcements_role instanceof WP_Role ) {
			$anchor_announcements_role->remove_cap( 'anchor_send_announcements' );
		}
	}
}

/*
 * -- Anchor Translate -----------------------------------------------------
 * Machine translations of public copy and a character tally: both can be rebuilt, so nothing is kept.
 * Mirrors anchor-translate/includes/class-schema.php (tables, DB option, cron) and
 * anchor-translate.php (OPTION_KEY), plus the breakers (one for the site and one per language), clean-up marker, the
 * list of large pages and older leftovers. The visitor cookie anchor_translate_private expires after 15 minutes.
 */
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}anchor_translate_phrases" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}anchor_translate_ledger" );  // phpcs:ignore WordPress.DB.DirectDatabaseQuery

delete_option( 'anchor_translate_options' );
delete_option( 'anchor_translate_db_version' );
delete_option( 'anchor_translate_budget' );
delete_option( 'anchor_translate_install_failed' );
delete_option( 'anchor_translate_large_pages' );
delete_option( 'anchor_translate_legacy_removed' );
delete_option( 'anchor_translate_rewrite_version' );
if ( false !== get_option( 'anchor_translate_global_version' ) ) {
	// The first releases named their transients at_*.
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_at\_%' OR option_name LIKE '\_transient\_timeout\_at\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	delete_option( 'anchor_translate_global_version' );
}
foreach ( $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'anchor\_translate\_breaker%'" ) as $anchor_translate_breaker ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	delete_option( $anchor_translate_breaker );
}

wp_clear_scheduled_hook( 'anchor_translate_prune_phrases' );

// Phrase and page transients left by earlier versions.
$wpdb->query(
	"DELETE FROM {$wpdb->options}
	 WHERE option_name LIKE '\_transient\_anchor\_translate\_%'
	    OR option_name LIKE '\_transient\_timeout\_anchor\_translate\_%'"
); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

/*
 * -- (next module with persistent artifacts goes here) -------------------
 */
