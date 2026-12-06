<?php
/**
 * Iteras access-check helpers.
 *
 * Copied from Go:Publish Essentials so this plugin can function independently.
 * All functions are guarded with if ( ! function_exists() ) so they coexist
 * safely if Essentials is also active.
 *
 * @package GopublishIterasBlock
 * @since   0.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Returns true if the current visitor has a valid Iteras subscription pass
 * for at least one of the given paywall IDs.
 *
 * Replicates the access check used by [iteras-if-logged-in paywallid="…"] so
 * it can be called from PHP templates. WordPress editors (edit_pages cap) are
 * always granted access, consistent with the shortcode's own behaviour.
 *
 * Usage:
 *   if ( iteras_user_has_access( 'abc123,def456' ) ) { ... }
 *   if ( iteras_user_has_access( [ 'abc123', 'def456' ] ) ) { ... }
 *   if ( iteras_user_has_access() ) { ... }  // uses plugin's configured paywalls
 *
 * @param string|string[] $paywall_ids Comma-separated string or array of paywall IDs.
 *                                     Falls back to the plugin's configured paywalls when empty.
 * @return bool
 */
if ( ! function_exists( 'iteras_user_has_access' ) ) {
	function iteras_user_has_access( $paywall_ids = '' ): bool {
		if ( ! class_exists( 'Iteras' ) ) {
			return false;
		}

		$iteras = Iteras::get_instance();

		if ( empty( $iteras->settings['paywall_server_side_validation'] ) ) {
			return false;
		}

		// Editors always get access — consistent with [iteras-if-logged-in] behaviour.
		if ( current_user_can( 'edit_pages' ) ) {
			return true;
		}

		// Normalise to an array, falling back to the plugin's configured paywalls.
		if ( is_string( $paywall_ids ) && $paywall_ids !== '' ) {
			$paywall_ids = $iteras->parse_paywall_ids( $paywall_ids );
		}
		if ( empty( $paywall_ids ) ) {
			$paywall_ids = $iteras->get_paywall_ids();
		}

		if ( ! isset( $_COOKIE['iteraspass'] ) ) {
			return false;
		}

		return _iteras_pass_authorized(
			sanitize_text_field( wp_unslash( $_COOKIE['iteraspass'] ) ),
			$paywall_ids,
			$iteras->settings['signing_key'] ?? ''
		);
	}
}

/**
 * Returns the paywall IDs assigned to a post via its post meta, normalised
 * to an array. Returns null when there's no Iteras plugin active or no
 * post to resolve (distinct from an empty array, which means the post
 * resolved fine but has no paywall assigned — freely accessible).
 *
 * Usage:
 *   iteras_get_post_paywall_ids()             // current post in the loop
 *   iteras_get_post_paywall_ids( $post->ID )
 *
 * @param int|null $post_id Post ID. Defaults to the current global post.
 * @return string[]|null
 */
if ( ! function_exists( 'iteras_get_post_paywall_ids' ) ) {
	function iteras_get_post_paywall_ids( ?int $post_id = null ): ?array {
		if ( ! class_exists( 'Iteras' ) ) {
			return null;
		}

		if ( $post_id === null ) {
			$post_id = get_the_ID();
		}

		if ( ! $post_id ) {
			return null;
		}

		$paywall_ids = get_post_meta( $post_id, Iteras::POST_META_KEY, true );

		// Backwards compatibility: old single-value meta ("user" or "sub") maps to all paywalls.
		if ( ! is_array( $paywall_ids ) && in_array( $paywall_ids, [ 'user', 'sub' ], true ) ) {
			$paywall_ids = Iteras::get_instance()->get_paywall_ids();
		}

		return is_array( $paywall_ids ) ? $paywall_ids : [];
	}
}

/**
 * Returns true if the given post has any paywall(s) assigned at all — a
 * plain post-level fact, independent of the current visitor's access and
 * independent of iteras_user_has_access_for_post(). Use this to mark "this
 * is premium content" (e.g. a badge shown to every visitor regardless of
 * their own access); use iteras_user_has_access_for_post() instead to
 * decide what the *current visitor* is allowed to see.
 *
 * Built on iteras_get_post_paywall_ids(), so it shares that function's
 * null-safety: when Iteras isn't active, this returns false (consistent
 * with this plugin's fail-open behaviour — nothing is "paywalled" when the
 * paywall system itself isn't running), same as an empty array of IDs.
 *
 * @param int|null $post_id Post ID. Defaults to the current global post.
 * @return bool
 */
if ( ! function_exists( 'iteras_is_post_paywalled' ) ) {
	function iteras_is_post_paywalled( ?int $post_id = null ): bool {
		return ! empty( iteras_get_post_paywall_ids( $post_id ) );
	}
}

/**
 * Returns Iteras' own "Default paywall access for new posts" setting,
 * normalised to an array — the same shape iteras_get_post_paywall_ids()
 * and iteras_user_has_access() expect.
 *
 * This is a pure UI default: Iteras only uses it to pre-tick a checkbox in
 * the post-editor metabox for posts that don't have paywall meta saved yet
 * (Iteras_Admin::paywall_post_meta_box(), iteras/admin/iteras-admin.php) —
 * it's never applied to a post automatically just by existing. The
 * underlying setting is always either '' ("Everybody") or a single paywall
 * ID, never multiple (it's a plain <select>, not a checkbox list).
 *
 * @return string[]|null Empty array when set to "Everybody", a one-element
 *                        array holding the default paywall ID otherwise.
 *                        Null when the Iteras plugin isn't active.
 */
if ( ! function_exists( 'iteras_get_default_paywall_ids' ) ) {
	function iteras_get_default_paywall_ids(): ?array {
		if ( ! class_exists( 'Iteras' ) ) {
			return null;
		}

		$default_access = Iteras::get_instance()->settings['default_access'] ?? '';

		return $default_access !== '' ? [ $default_access ] : [];
	}
}

/**
 * Returns true if the current visitor has access to a specific post's paywalled content.
 *
 * Looks up the paywall IDs assigned to the post via iteras_get_post_paywall_ids()
 * and delegates to iteras_user_has_access(). Falls back to the global $post when
 * no ID is given.
 *
 * Usage:
 *   if ( iteras_user_has_access_for_post() ) { ... }        // current post in the loop
 *   if ( iteras_user_has_access_for_post( $post->ID ) ) { ... }
 *
 * @param int|null $post_id Post ID. Defaults to the current global post.
 * @return bool
 */
if ( ! function_exists( 'iteras_user_has_access_for_post' ) ) {
	function iteras_user_has_access_for_post( ?int $post_id = null ): bool {
		$paywall_ids = iteras_get_post_paywall_ids( $post_id );

		// No Iteras plugin, or no post to check — deny access.
		if ( $paywall_ids === null ) {
			return false;
		}

		// No paywall assigned means the content is freely accessible.
		if ( empty( $paywall_ids ) ) {
			return true;
		}

		return iteras_user_has_access( $paywall_ids );
	}
}

/**
 * Returns a single value, deduped across a post's paywall IDs, from the
 * per-paywall config saved by the "Iteras Paywall CTA" settings screen (see
 * inc/admin-settings.php) — shared logic behind
 * iteras_get_paywall_cta_pattern_id_for_post() and
 * iteras_get_paywall_label_for_post().
 *
 * A post can carry several paywall IDs. If they resolve to zero or to more
 * than one distinct non-empty value for the given $field, there's no single
 * correct answer, so this returns null — callers should fall back to the
 * "Default" tab's value instead, see iteras_get_default_paywall_cta_pattern_id()
 * and iteras_get_default_paywall_cta_label().
 *
 * @param int|null $post_id Post ID. Defaults to the current global post.
 * @param string   $field   'pattern_id' or 'label'.
 * @return string|null
 */
if ( ! function_exists( 'iteras_get_paywall_cta_field_for_post' ) ) {
	function iteras_get_paywall_cta_field_for_post( ?int $post_id, string $field ): ?string {
		$paywall_ids = iteras_get_post_paywall_ids( $post_id );

		if ( empty( $paywall_ids ) ) {
			return null;
		}

		$paywalls = get_option( 'gopublish_iteras_paywall_cta_settings', [] )['paywalls'] ?? [];

		// Collect distinct non-empty values (as keys, to dedupe cheaply).
		$values = [];
		foreach ( $paywall_ids as $paywall_id ) {
			$value = $paywalls[ $paywall_id ][ $field ] ?? '';
			if ( $value !== '' && $value !== 0 ) {
				$values[ $value ] = true;
			}
		}
		$values = array_keys( $values );

		return count( $values ) === 1 ? (string) $values[0] : null;
	}
}

/**
 * Returns the single, unambiguous synced-pattern ID whose content should
 * replace the default paywall content to unlock a post, based on the
 * paywall_id -> pattern_id mapping saved by the "Iteras Paywall CTA"
 * settings screen. Null when ambiguous or unmapped — see
 * iteras_get_default_paywall_cta_pattern_id() for the fallback.
 *
 * @param int|null $post_id Post ID. Defaults to the current global post.
 * @return int|null
 */
if ( ! function_exists( 'iteras_get_paywall_cta_pattern_id_for_post' ) ) {
	function iteras_get_paywall_cta_pattern_id_for_post( ?int $post_id = null ): ?int {
		$pattern_id = iteras_get_paywall_cta_field_for_post( $post_id, 'pattern_id' );

		return $pattern_id !== null ? (int) $pattern_id : null;
	}
}

/**
 * Returns the single, unambiguous label text for a post, based on the
 * paywall_id -> label mapping saved by the "Iteras Paywall CTA" settings
 * screen. Null when ambiguous or unmapped — see
 * iteras_get_default_paywall_cta_label() for the fallback.
 *
 * @param int|null $post_id Post ID. Defaults to the current global post.
 * @return string|null
 */
if ( ! function_exists( 'iteras_get_paywall_label_for_post' ) ) {
	function iteras_get_paywall_label_for_post( ?int $post_id = null ): ?string {
		return iteras_get_paywall_cta_field_for_post( $post_id, 'label' );
	}
}

/**
 * Returns the synced-pattern ID configured on the "Default" tab of the
 * "Iteras Paywall CTA" settings screen — used whenever a post's paywall IDs
 * don't resolve to exactly one specific pattern.
 *
 * @return int 0 when no default pattern is configured.
 */
if ( ! function_exists( 'iteras_get_default_paywall_cta_pattern_id' ) ) {
	function iteras_get_default_paywall_cta_pattern_id(): int {
		$settings = get_option( 'gopublish_iteras_paywall_cta_settings', [] );

		return (int) ( $settings['default']['pattern_id'] ?? 0 );
	}
}

/**
 * Returns the label text configured on the "Default" tab of the
 * "Iteras Paywall CTA" settings screen — used whenever a post's paywall IDs
 * don't resolve to exactly one specific label.
 *
 * @return string Empty string when no default label is configured.
 */
if ( ! function_exists( 'iteras_get_default_paywall_cta_label' ) ) {
	function iteras_get_default_paywall_cta_label(): string {
		$settings = get_option( 'gopublish_iteras_paywall_cta_settings', [] );

		return $settings['default']['label'] ?? '';
	}
}

/**
 * Returns true if the given paywall ID is configured, in Iteras' own
 * settings (its "Grant pass to" dropdown, synced into the `grant_pass_to`
 * field on each entry in `Iteras::get_instance()->settings['paywalls']`),
 * to treat a registered-but-not-subscribed ("user" level) Iteras pass as
 * sufficient access, not just a paying subscription ("sub" level).
 *
 * Through Iteras 1.x, this was this plugin's own setting (a checkbox on the
 * "Iteras Paywall CTA" settings screen), because Iteras' own pass_authorized()
 * only ever recognised "sub" level with no way to extend it — and because
 * unwalling a post via a filter made Iteras' own cache-prevention blind to
 * why, a real production bug this plugin had to separately patch around
 * (see the 1.3.0 changelog entry). Iteras 2.1.0 made this setting native —
 * per-paywall, in its own admin screen — correctly cache-safe by
 * construction, so this plugin's own version of it was retired in favour of
 * reading Iteras' setting directly. Requires clicking "Synchronize" on
 * Settings → ITERAS after an Iteras update for `grant_pass_to` to appear in
 * the synced data at all.
 *
 * Returns false (the conservative, "sub" required default) when Iteras
 * isn't active, or when running an Iteras version from before 2.1.0 that
 * doesn't sync this field at all — not an error case, just nothing to read.
 *
 * @param string $paywall_id
 * @return bool
 */
if ( ! function_exists( 'iteras_paywall_allows_user_level' ) ) {
	function iteras_paywall_allows_user_level( string $paywall_id ): bool {
		if ( ! class_exists( 'Iteras' ) ) {
			return false;
		}

		$paywalls = Iteras::get_instance()->settings['paywalls'] ?? [];

		foreach ( $paywalls as $paywall ) {
			if ( ( $paywall['paywall_id'] ?? null ) === $paywall_id ) {
				return ( $paywall['grant_pass_to'] ?? null ) === 'user';
			}
		}

		return false;
	}
}

/**
 * Validates an Iteras pass cookie value against a list of paywall IDs.
 *
 * This replicates Iteras::pass_authorized(), which is a private method and
 * cannot be called from outside the class. Prefixed with an underscore to
 * signal it is an internal helper; use iteras_user_has_access() instead.
 *
 * Mirrors Iteras' own 2.1.0+ access_level_sufficient()/get_paywalls_access_level()
 * semantics exactly: a "user" level pass is sufficient when *any* paywall in
 * $restriction allows it (iteras_paywall_allows_user_level()), not only the
 * specific paywall ID the pass entry matched — "the most permissive paywall
 * decides" for the whole restriction set, per Iteras' own comment on
 * get_paywalls_access_level(). On an Iteras version before 2.1.0 (no
 * grant_pass_to data to read), iteras_paywall_allows_user_level() always
 * returns false, so this falls back to Iteras' original "sub" level only.
 *
 * @param string   $pass        Raw value of the iteraspass cookie.
 * @param string[] $restriction List of paywall IDs to check against.
 * @param string   $signing_key HMAC signing key from plugin settings.
 * @return bool
 */
if ( ! function_exists( '_iteras_pass_authorized' ) ) {
	function _iteras_pass_authorized( string $pass, array $restriction, string $signing_key ): bool {
		$pos = strrpos( $pass, '/' );
		if ( $pos === false ) {
			return false;
		}

		$data      = substr( $pass, 0, $pos );
		$sig       = substr( $pass, $pos + 1 );
		$sig_parts = explode( ':', $sig, 2 );
		$algo_name = $sig_parts[0] ?? '';
		$hmac      = $sig_parts[1] ?? '';

		$algo = [ 'sha1' => 'sha1', 'sha256' => 'sha256' ][ $algo_name ] ?? null;
		if ( ! $algo ) {
			return false;
		}

		$computed_hmac = hash_hmac( $algo, $data, $signing_key );

		// Skip HMAC verification when no signing key is configured (mirrors original behaviour).
		if ( $computed_hmac !== false && $signing_key && ! hash_equals( $computed_hmac, $hmac ) ) {
			return false;
		}

		$parts  = explode( '|', $data );
		$expiry = strtotime( $parts[2] ?? '' );
		if ( $expiry === false || $expiry < time() ) {
			return false;
		}

		if ( count( $parts ) >= 2 ) {
			$access_levels    = explode( ',', $parts[0] );
			$pass_paywall_ids = explode( ',', $parts[1] );
			$access           = array_combine( $pass_paywall_ids, $access_levels );

			// "Most permissive paywall decides" for the whole restriction —
			// matches Iteras' own get_paywalls_access_level() exactly.
			$user_level_sufficient = false;
			foreach ( $restriction as $r ) {
				if ( iteras_paywall_allows_user_level( $r ) ) {
					$user_level_sufficient = true;
					break;
				}
			}

			foreach ( $restriction as $r ) {
				$level = $access[ $r ] ?? null;

				if ( $level === 'sub' || ( $level === 'user' && $user_level_sufficient ) ) {
					return true;
				}
			}
		}

		return false;
	}
}

/**
 * Returns the current visitor's Iteras customer ID, read directly from the
 * signed iteraspass cookie — no API call needed.
 *
 * Iteras' own docs (https://app.iteras.dk/api/docs/guides/identity/) say
 * the cookie "carries the access level and customer number", but neither
 * Iteras' own pass_authorized() nor _iteras_pass_authorized() above ever
 * reads it — both only parse access_levels|paywall_ids|expiry (indices 0-2
 * of the pipe-separated data segment) and silently discard the rest. A real
 * captured cookie confirmed the full format is actually:
 *
 *   {access_levels}|{paywall_ids}|{expiry}|{customer_id}|{client_ip}/{algo}:{hmac}
 *
 * This is the customer's account-level ID, not a per-subscription ID — one
 * customer can have more than one active subscription; distinguishing
 * those would need an API call to GET /api/customers/?id=... instead (see
 * https://app.iteras.dk/api/docs/server/retrievingcustomers/).
 *
 * Verifies the HMAC signature and expiry first, same checks
 * _iteras_pass_authorized() does — a forged or expired cookie never
 * returns an ID, even though this doesn't itself grant or check access to
 * anything.
 *
 * @return string|null Customer ID, or null when there's no valid pass.
 */
if ( ! function_exists( 'iteras_get_customer_id' ) ) {
	function iteras_get_customer_id(): ?string {
		if ( ! class_exists( 'Iteras' ) || empty( $_COOKIE['iteraspass'] ) ) {
			return null;
		}

		$iteras      = Iteras::get_instance();
		$signing_key = $iteras->settings['signing_key'] ?? '';
		$pass        = sanitize_text_field( wp_unslash( $_COOKIE['iteraspass'] ) );

		$pos = strrpos( $pass, '/' );
		if ( $pos === false ) {
			return null;
		}

		$data      = substr( $pass, 0, $pos );
		$sig       = substr( $pass, $pos + 1 );
		$sig_parts = explode( ':', $sig, 2 );
		$algo_name = $sig_parts[0] ?? '';
		$hmac      = $sig_parts[1] ?? '';

		$algo = [ 'sha1' => 'sha1', 'sha256' => 'sha256' ][ $algo_name ] ?? null;
		if ( ! $algo ) {
			return null;
		}

		$computed_hmac = hash_hmac( $algo, $data, $signing_key );

		// Skip HMAC verification when no signing key is configured (mirrors original behaviour).
		if ( $computed_hmac !== false && $signing_key && ! hash_equals( $computed_hmac, $hmac ) ) {
			return null;
		}

		$parts  = explode( '|', $data );
		$expiry = strtotime( $parts[2] ?? '' );
		if ( $expiry === false || $expiry < time() ) {
			return null;
		}

		$customer_id = $parts[3] ?? '';

		return $customer_id !== '' ? $customer_id : null;
	}
}
