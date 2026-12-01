<?php
/**
 * One-time migration: for every paywall with "allow_user_level" enabled in
 * this plugin's own settings (gopublish_iteras_paywall_cta_settings), find
 * every post assigned to that paywall and set its native Iteras
 * "iteras_paywall_access" meta to "user" — the same end-state Iteras' own
 * bulk action (2.0.0+) would produce, so these posts keep working once the
 * plugin's own override filter defers to Iteras' native mechanism.
 *
 * Dry-run by default — only reports what it would change. Pass a plain
 * "apply" positional argument (not "--apply" — wp-cli's own parser treats
 * anything starting with "--" as an option for eval-file itself, not a
 * value passed through to the script) to actually write the meta.
 *
 * Usage:
 *   studio wp eval-file wp-content/plugins/gopublish-iteras-block/bin/migrate-user-level-to-native.php
 *   studio wp eval-file wp-content/plugins/gopublish-iteras-block/bin/migrate-user-level-to-native.php apply
 */

if ( ! class_exists( 'Iteras' ) ) {
	echo "Iteras plugin is not active — nothing to migrate.\n";
	return;
}

$apply = in_array( 'apply', $args ?? [], true );

$settings = get_option( 'gopublish_iteras_paywall_cta_settings', [] );
$paywalls = $settings['paywalls'] ?? [];

$user_level_paywalls = [];
foreach ( $paywalls as $id => $config ) {
	if ( ! empty( $config['allow_user_level'] ) ) {
		$user_level_paywalls[] = $id;
	}
}

if ( empty( $user_level_paywalls ) ) {
	echo "No paywalls have \"allow_user_level\" enabled — nothing to migrate.\n";
	return;
}

echo "Paywalls with \"Registered users\" enabled: " . implode( ', ', $user_level_paywalls ) . "\n\n";

$post_ids = [];
foreach ( $user_level_paywalls as $paywall_id ) {
	$found = get_posts(
		[
			'post_type'      => 'any',
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'meta_query'     => [
				[
					'key'     => Iteras::POST_META_KEY,
					'value'   => '"' . $paywall_id . '"', // serialized array needle
					'compare' => 'LIKE',
				],
			],
		]
	);
	foreach ( $found as $post_id ) {
		$post_ids[ $post_id ] = true;
	}
}

$post_ids = array_keys( $post_ids );

if ( empty( $post_ids ) ) {
	echo "No posts are currently assigned to those paywalls — nothing to migrate.\n";
	return;
}

echo count( $post_ids ) . " post(s) assigned to a \"Registered users\" paywall:\n\n";

$to_change  = [];
$unchanged  = [];

foreach ( $post_ids as $post_id ) {
	$current = Iteras::get_instance()->get_post_access_level( $post_id );
	$title   = get_the_title( $post_id );
	$row     = "  #{$post_id} ({$current}) — {$title}";

	if ( $current === 'user' ) {
		$unchanged[] = $row . '  [already "user", no change needed]';
		continue;
	}

	$to_change[] = $row . '  [-> would set to "user"]';

	if ( $apply ) {
		update_post_meta( $post_id, Iteras::POST_ACCESS_META_KEY, 'user' );
	}
}

foreach ( array_merge( $to_change, $unchanged ) as $row ) {
	echo $row . "\n";
}

echo "\n";
echo count( $to_change ) . " post(s) " . ( $apply ? 'updated' : 'would be updated' ) . ".\n";
echo count( $unchanged ) . " post(s) already correct.\n";

if ( ! $apply ) {
	echo "\nDry run only — nothing was changed. Re-run with 'apply' to write these changes.\n";
}
