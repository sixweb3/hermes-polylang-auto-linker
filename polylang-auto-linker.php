<?php
/**
 * Plugin Name: Hermes Polylang Auto Linker
 * Description: Admin-authenticated REST API for linking complete post and page translation groups.
 * Version: 1.1.2
 * Requires at least: 6.8
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 * Text Domain: hermes-polylang-auto-linker
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Provides a REST operation for the automated publisher to link an explicit full language map.
 * It never infers relationships from titles, slugs, or content similarity.
 */
final class Hermes_Polylang_Auto_Link {
	const REST_NAMESPACE = 'hermes-polylang/v1';
	const LOCK_PREFIX    = 'hermes_pll_link_';

	/** Register an admin-only JSON route. */
	public static function register_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			'/link',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'link_group' ),
				'permission_callback' => array( __CLASS__, 'authorize_request' ),
				'args'                => array(
					'source_post_id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => array( __CLASS__, 'sanitize_source_id' ),
					),
					'translations'   => array(
						'type'     => 'object',
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/link-page',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'link_page_group' ),
				'permission_callback' => array( __CLASS__, 'authorize_request' ),
				'args'                => array(
					'source_page_id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => array( __CLASS__, 'sanitize_source_id' ),
					),
					'translations'   => array(
						'type'     => 'object',
						'required' => true,
					),
				),
			)
		);
	}

	/** Only administrators may create cross-post translation relationships. */
	public static function authorize_request() {
		return function_exists( 'current_user_can' ) && current_user_can( 'manage_options' );
	}

	/** Parse a positive WordPress post ID; reject everything else. */
	public static function sanitize_source_id( $value ) {
		if ( is_int( $value ) ) {
			return $value > 0 && $value <= 2147483647 ? $value : 0;
		}
		if ( ! is_string( $value ) ) {
			return 0;
		}

		$value = trim( $value );
		if ( ! preg_match( '/\A[1-9][0-9]{0,18}\z/', $value ) ) {
			return 0;
		}

		$id = (int) $value;
		return $id > 0 && $id <= 2147483647 ? $id : 0;
	}

	/** Validate, link, and read back a complete map of published language versions. */
	public static function link_group( $request ) {
		if ( ! self::authorize_request() ) {
			return self::error( 'hermes_pll_forbidden', 'Only administrators may link translation groups.', 403 );
		}

		$source_id = self::sanitize_source_id( $request->get_param( 'source_post_id' ) );
		$raw_map   = $request->get_param( 'translations' );
		if ( ! $source_id || ( ! is_array( $raw_map ) && ! is_object( $raw_map ) ) ) {
			return self::error( 'hermes_pll_invalid_request', 'A source post ID and language-to-post map are required.', 400 );
		}

		if ( is_object( $raw_map ) ) {
			$raw_map = get_object_vars( $raw_map );
		}

		$required = array( 'pll_get_post_language', 'pll_get_post_translations', 'pll_save_post_translations', 'pll_languages_list', 'pll_default_language' );
		foreach ( $required as $function ) {
			if ( ! function_exists( $function ) ) {
				return self::error( 'hermes_pll_unavailable', 'Polylang is not active or its public API is unavailable.', 503 );
			}
		}

		$prevalidated = self::validate_map( $source_id, $raw_map );
		if ( is_wp_error( $prevalidated ) ) {
			return $prevalidated;
		}

		$lock = self::acquire_group_lock();
		if ( false === $lock ) {
			return self::error( 'hermes_pll_group_busy', 'Another request is linking a translation group; retry the same request.', 409 );
		}
		if ( ! is_array( $lock ) ) {
			return self::error( 'hermes_pll_lock_unavailable', 'The database could not provide a safe advisory lock.', 503 );
		}

		try {
			$translations = self::validate_map( $source_id, $raw_map );
			if ( is_wp_error( $translations ) ) {
				return $translations;
			}

			if ( self::is_already_linked( $translations ) ) {
				return new WP_REST_Response(
					array(
						'linked'         => true,
						'already_linked' => true,
						'source_post_id' => $source_id,
						'translations'   => $translations,
					),
					200
				);
			}

			if ( ! self::lock_is_held( $lock ) ) {
				return self::error( 'hermes_pll_lock_lost', 'The database connection lost the translation-group lock before linking; retry the request.', 503 );
			}

			pll_save_post_translations( $translations );

			if ( ! self::lock_is_held( $lock ) ) {
				if ( self::is_already_linked( $translations ) ) {
					return new WP_REST_Response(
						array(
							'linked'         => true,
							'already_linked' => false,
							'source_post_id' => $source_id,
							'translations'   => $translations,
						),
						200
					);
				}
				return self::error( 'hermes_pll_lock_lost', 'The database connection lost the translation-group lock during linking; verify the group and retry if needed.', 503 );
			}

			if ( ! self::is_already_linked( $translations ) ) {
				return self::error( 'hermes_pll_readback_failed', 'Polylang did not return the requested complete translation group.', 500 );
			}

			self::audit_log( $source_id, count( $translations ) );

			return new WP_REST_Response(
				array(
					'linked'         => true,
					'already_linked' => false,
					'source_post_id' => $source_id,
					'translations'   => $translations,
				),
				200
			);
		} finally {
			self::release_lock( $lock );
		}
	}

	/** Validate, assign languages, link, and read back a complete page translation map. */
	public static function link_page_group( $request ) {
		if ( ! self::authorize_request() ) {
			return self::error( 'hermes_pll_forbidden', 'Only administrators may link translation groups.', 403 );
		}

		$source_id = self::sanitize_source_id( $request->get_param( 'source_page_id' ) );
		$raw_map   = $request->get_param( 'translations' );
		if ( ! $source_id || ( ! is_array( $raw_map ) && ! is_object( $raw_map ) ) ) {
			return self::error( 'hermes_pll_invalid_request', 'A source page ID and language-to-page map are required.', 400 );
		}
		if ( is_object( $raw_map ) ) {
			$raw_map = get_object_vars( $raw_map );
		}

		$required = array( 'pll_get_post_language', 'pll_get_post_translations', 'pll_save_post_translations', 'pll_set_post_language', 'pll_languages_list', 'pll_default_language' );
		foreach ( $required as $function ) {
			if ( ! function_exists( $function ) ) {
				return self::error( 'hermes_pll_unavailable', 'Polylang is not active or its public API is unavailable.', 503 );
			}
		}

		$prevalidated = self::validate_page_map( $source_id, $raw_map );
		if ( is_wp_error( $prevalidated ) ) {
			return $prevalidated;
		}

		$lock = self::acquire_group_lock();
		if ( false === $lock ) {
			return self::error( 'hermes_pll_group_busy', 'Another request is linking a translation group; retry the same request.', 409 );
		}
		if ( ! is_array( $lock ) ) {
			return self::error( 'hermes_pll_lock_unavailable', 'The database could not provide a safe advisory lock.', 503 );
		}

		try {
			$translations = self::validate_page_map( $source_id, $raw_map );
			if ( is_wp_error( $translations ) ) {
				return $translations;
			}

			if ( self::is_already_linked( $translations ) ) {
				return new WP_REST_Response(
					array(
						'linked'         => true,
						'already_linked' => true,
						'source_page_id' => $source_id,
						'translations'   => $translations,
					),
					200
				);
			}

			if ( ! self::lock_is_held( $lock ) ) {
				return self::error( 'hermes_pll_lock_lost', 'The database connection lost the translation-group lock before linking; retry the request.', 503 );
			}

			foreach ( $translations as $language => $page_id ) {
				if ( ! self::lock_is_held( $lock ) ) {
					return self::error( 'hermes_pll_lock_lost', 'The translation-group lock was lost during page language assignment; some languages may already have changed. Read back current_languages before retrying.', 503, array( 'current_languages' => self::page_language_snapshot( $translations ) ) );
				}

				if ( pll_get_post_language( (int) $page_id, 'slug' ) !== $language ) {
					pll_set_post_language( (int) $page_id, $language );
					if ( ! self::lock_is_held( $lock ) ) {
						return self::error( 'hermes_pll_lock_lost', 'The translation-group lock was lost during page language assignment; some languages may already have changed. Read back current_languages before retrying.', 503, array( 'current_languages' => self::page_language_snapshot( $translations ) ) );
					}
				}
			}
			foreach ( $translations as $language => $page_id ) {
				if ( pll_get_post_language( (int) $page_id, 'slug' ) !== $language ) {
					return self::error( 'hermes_pll_language_assignment_failed', 'Polylang did not assign the requested language to every page; read back current_languages and retry after resolving any conflicts.', 500, array( 'current_languages' => self::page_language_snapshot( $translations ) ) );
				}
			}

			if ( ! self::lock_is_held( $lock ) ) {
				return self::error( 'hermes_pll_lock_lost', 'The database connection lost the translation-group lock during page language assignment; verify the group and retry if needed.', 503 );
			}

			$revalidated = self::validate_page_map( $source_id, $translations );
			if ( is_wp_error( $revalidated ) ) {
				return $revalidated;
			}
			if ( ! self::lock_is_held( $lock ) ) {
				return self::error( 'hermes_pll_lock_lost', 'The database connection lost the translation-group lock before saving the page translation group; read back current_languages and retry if needed.', 503, array( 'current_languages' => self::page_language_snapshot( $translations ) ) );
			}

			pll_save_post_translations( $translations );

			if ( ! self::lock_is_held( $lock ) ) {
				if ( self::is_already_linked( $translations ) ) {
					return new WP_REST_Response(
						array(
							'linked'         => true,
							'already_linked' => false,
							'source_page_id' => $source_id,
							'translations'   => $translations,
						),
						200
					);
				}
				return self::error( 'hermes_pll_lock_lost', 'The database connection lost the translation-group lock during linking; verify the group and retry if needed.', 503 );
			}

			if ( ! self::is_already_linked( $translations ) ) {
				return self::error( 'hermes_pll_readback_failed', 'Polylang did not return the requested complete page translation group.', 500 );
			}

			self::audit_log( $source_id, count( $translations ) );

			return new WP_REST_Response(
				array(
					'linked'         => true,
					'already_linked' => false,
					'source_page_id' => $source_id,
					'translations'   => $translations,
				),
				200
			);
		} finally {
			self::release_lock( $lock );
		}
	}

	/** Validate a complete, published, one-page-per-language map without overwriting other groups. */
	private static function validate_page_map( $source_id, $raw_map ) {
		$languages = pll_languages_list( array( 'hide_empty' => false ) );
		if ( ! is_array( $languages ) || empty( $languages ) ) {
			return self::error( 'hermes_pll_no_languages', 'Polylang returned no configured languages.', 409 );
		}

		$languages    = array_values( array_unique( $languages ) );
		$default_lang = pll_default_language( 'slug' );
		if ( ! is_string( $default_lang ) || ! in_array( $default_lang, $languages, true ) ) {
			return self::error( 'hermes_pll_default_language_missing', 'The Polylang default language is invalid.', 409 );
		}
		if ( count( $raw_map ) !== count( $languages ) ) {
			return self::error( 'hermes_pll_incomplete_group', 'Provide exactly one published page for every configured language.', 400 );
		}

		$translations = array();
		$seen_ids     = array();
		foreach ( $raw_map as $language => $page_id ) {
			if ( ! is_string( $language ) || ! in_array( $language, $languages, true ) ) {
				return self::error( 'hermes_pll_unknown_language', 'The map contains a language not configured in Polylang.', 400 );
			}

			$page_id = self::sanitize_source_id( $page_id );
			if ( ! $page_id ) {
				return self::error( 'hermes_pll_invalid_page_id', 'Every language must map to a positive page ID.', 400 );
			}
			if ( isset( $seen_ids[ $page_id ] ) ) {
				return self::error( 'hermes_pll_duplicate_page', 'A page ID cannot represent more than one language.', 400 );
			}

			$page = get_post( $page_id );
			if ( ! is_object( $page ) || 'page' !== $page->post_type ) {
				return self::error( 'hermes_pll_invalid_page', 'Every mapped ID must be an existing page.', 400 );
			}
			if ( 'publish' !== get_post_status( $page_id ) ) {
				return self::error( 'hermes_pll_unpublished_page', 'Every mapped page must be published before linking.', 409 );
			}
			if ( ! current_user_can( 'edit_post', $page_id ) ) {
				return self::error( 'hermes_pll_forbidden_page', 'The current administrator cannot edit every mapped page.', 403 );
			}

			$current_lang = pll_get_post_language( $page_id, 'slug' );
			if ( $current_lang !== $language ) {
				$existing     = pll_get_post_translations( $page_id );
				$existing_ids = is_array( $existing ) ? array_unique( array_map( 'intval', array_values( $existing ) ) ) : array();
				if ( count( $existing_ids ) > 1 ) {
					return self::error( 'hermes_pll_page_language_conflict', 'A page in an existing translation group has a different language; no language was changed.', 409 );
				}
			}

			$translations[ $language ] = $page_id;
			$seen_ids[ $page_id ]      = true;
		}

		if ( ! isset( $translations[ $default_lang ] ) || (int) $translations[ $default_lang ] !== $source_id ) {
			return self::error( 'hermes_pll_invalid_source', 'source_page_id must be the default-language page in the map.', 400 );
		}

		ksort( $translations, SORT_STRING );
		$member_ids = array_fill_keys( array_map( 'intval', array_values( $translations ) ), true );
		foreach ( $translations as $page_id ) {
			$existing = pll_get_post_translations( (int) $page_id );
			if ( ! is_array( $existing ) ) {
				continue;
			}
			foreach ( $existing as $existing_id ) {
				$existing_id = (int) $existing_id;
				if ( $existing_id !== (int) $page_id && ! isset( $member_ids[ $existing_id ] ) ) {
					return self::error( 'hermes_pll_existing_group_conflict', 'A mapped page already belongs to a different translation group.', 409 );
				}
			}
		}

		return $translations;
	}

	/** Validate a complete, published, one-post-per-configured-language map. */
	private static function validate_map( $source_id, $raw_map ) {
		$languages = pll_languages_list( array( 'hide_empty' => false ) );
		if ( ! is_array( $languages ) || empty( $languages ) ) {
			return self::error( 'hermes_pll_no_languages', 'Polylang returned no configured languages.', 409 );
		}

		$languages    = array_values( array_unique( $languages ) );
		$default_lang = pll_default_language( 'slug' );
		if ( ! is_string( $default_lang ) || ! in_array( $default_lang, $languages, true ) ) {
			return self::error( 'hermes_pll_default_language_missing', 'The Polylang default language is invalid.', 409 );
		}

		if ( count( $raw_map ) !== count( $languages ) ) {
			return self::error( 'hermes_pll_incomplete_group', 'Provide exactly one published post for every configured language.', 400 );
		}

		$translations = array();
		$seen_ids     = array();
		foreach ( $raw_map as $language => $post_id ) {
			if ( ! is_string( $language ) || ! in_array( $language, $languages, true ) ) {
				return self::error( 'hermes_pll_unknown_language', 'The map contains a language not configured in Polylang.', 400 );
			}

			$post_id = self::sanitize_source_id( $post_id );
			if ( ! $post_id ) {
				return self::error( 'hermes_pll_invalid_post_id', 'Every language must map to a positive post ID.', 400 );
			}
			if ( isset( $seen_ids[ $post_id ] ) ) {
				return self::error( 'hermes_pll_duplicate_post', 'A post ID cannot represent more than one language.', 400 );
			}

			$post = get_post( $post_id );
			if ( ! is_object( $post ) || 'post' !== $post->post_type ) {
				return self::error( 'hermes_pll_invalid_post', 'Every mapped ID must be an existing standard post.', 400 );
			}
			if ( 'publish' !== get_post_status( $post_id ) ) {
				return self::error( 'hermes_pll_unpublished_post', 'Every mapped post must be published before linking.', 409 );
			}
			if ( pll_get_post_language( $post_id, 'slug' ) !== $language ) {
				return self::error( 'hermes_pll_language_mismatch', 'A post language does not match its map key.', 409 );
			}
			if ( ! current_user_can( 'edit_post', $post_id ) ) {
				return self::error( 'hermes_pll_forbidden_post', 'The current administrator cannot edit every mapped post.', 403 );
			}

			$translations[ $language ] = $post_id;
			$seen_ids[ $post_id ]      = true;
		}

		if ( ! isset( $translations[ $default_lang ] ) || (int) $translations[ $default_lang ] !== $source_id ) {
			return self::error( 'hermes_pll_invalid_source', 'source_post_id must be the default-language post in the map.', 400 );
		}

		ksort( $translations, SORT_STRING );
		$member_ids = array_fill_keys( array_map( 'intval', array_values( $translations ) ), true );
		foreach ( $translations as $post_id ) {
			$existing = pll_get_post_translations( (int) $post_id );
			if ( ! is_array( $existing ) ) {
				continue;
			}
			foreach ( $existing as $existing_id ) {
				$existing_id = (int) $existing_id;
				if ( $existing_id !== (int) $post_id && ! isset( $member_ids[ $existing_id ] ) ) {
					return self::error( 'hermes_pll_existing_group_conflict', 'A mapped post already belongs to a different translation group.', 409 );
				}
			}
		}

		return $translations;
	}

	/** Acquire a site-scoped lock; link operations are rare, so serialize them safely. */
	private static function acquire_group_lock() {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_var' ) || ! method_exists( $wpdb, 'get_row' ) ) {
			return null;
		}

		$blog_id   = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
		$db_name   = isset( $wpdb->dbname ) ? (string) $wpdb->dbname : ( defined( 'DB_NAME' ) ? DB_NAME : '' );
		$prefix    = isset( $wpdb->prefix ) ? (string) $wpdb->prefix : '';
		$lock_name = self::LOCK_PREFIX . md5( $db_name . ':' . $prefix . ':' . $blog_id . ':translation-groups' );
		$result    = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, 0 ) );

		if ( null === $result || false === $result ) {
			return null;
		}
		if ( '1' !== (string) $result ) {
			return false;
		}

		return array( 'name' => $lock_name );
	}

	/** Confirm the site lock is still owned by this exact WPDB connection. */
	private static function lock_is_held( $lock ) {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_row' ) ) {
			return false;
		}

		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT CONNECTION_ID() AS connection_id, IS_USED_LOCK(%s) AS lock_owner', $lock['name'] ) );
		return is_object( $row ) && ! empty( $row->connection_id ) && (int) $row->connection_id === (int) $row->lock_owner;
	}

	/** Release the advisory lock; DB disconnect also releases it. */
	private static function release_lock( $lock ) {
		global $wpdb;
		if ( is_object( $wpdb ) && method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'get_var' ) ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock['name'] ) );
		}
	}

	private static function is_already_linked( $expected ) {
		foreach ( $expected as $post_id ) {
			$actual = pll_get_post_translations( (int) $post_id );
			if ( ! is_array( $actual ) ) {
				return false;
			}
			$actual = array_map( 'intval', $actual );
			ksort( $actual, SORT_STRING );
			if ( $actual !== $expected ) {
				return false;
			}
		}
		return true;
	}

	/** Append one audit line on successful linking (source ID + language count only). */
	private static function audit_log( $source_id, $language_count ) {
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- intentional audit trail.
		error_log( sprintf( '[hermes-polylang] linked source=%d languages=%d user=%d', (int) $source_id, (int) $language_count, $user_id ) );
	}

	private static function page_language_snapshot( $translations ) {
		$languages = array();
		foreach ( $translations as $language => $page_id ) {
			$current_language         = pll_get_post_language( (int) $page_id, 'slug' );
			$languages[ $language ]    = is_string( $current_language ) ? $current_language : null;
		}
		return $languages;
	}

	private static function error( $code, $message, $status, $extra_data = array() ) {
		$data = array_merge( (array) $extra_data, array( 'status' => (int) $status ) );
		return new WP_Error( $code, $message, $data );
	}
}

add_action( 'rest_api_init', array( 'Hermes_Polylang_Auto_Link', 'register_routes' ), 10 );
