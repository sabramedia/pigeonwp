<?php
/**
 * Content feed for Pigeon AI.
 *
 * @since 1.8.0
 *
 * @package PigeonWP
 */

namespace PigeonWP;

/**
 * Class Content_Feed
 *
 * A keyed REST endpoint Pigeon AI reads the site's articles from, so readers can ask questions
 * about them. Pigeon pages through it with a change cursor: every post whose content or status
 * changed after the cursor, oldest change first, then the posts deleted since.
 *
 *   GET /wp-json/pigeon/v1/content        the articles (see get_content() for the parameters)
 *   GET /wp-json/pigeon/v1/content/info   site name, counts, the plugin version: a connection test
 *
 * Which articles Pigeon takes (a publish-date range) and the order of its first import are set in
 * Pigeon (AI > Settings), not here: Pigeon sends them as published_after, published_before and
 * order.
 *
 * Both answer only when the feed is on and the request carries the key, in an X-Pigeon-Key
 * header or as "Authorization: Bearer <key>". Send X-Pigeon-Key: many Apache hosts drop the
 * Authorization header before it reaches PHP.
 *
 * A post's change time is the later of its post_modified_gmt and CHANGED_META, which is stamped
 * on every status change. WordPress publishes a scheduled post without touching post_modified,
 * so a cursor on post_modified alone would never see it go live. A new scheduled post's
 * post_modified is its future publish time, so changes are served only once they are SETTLE
 * seconds old: the post shows up when it is due (a post published early with wp_publish_post()
 * keeps that future time and waits for it; publishing early in the editor resets both dates).
 *
 * @since 1.8.0
 */
class Content_Feed {

	/**
	 * The option holding the feed settings: enabled, key, post_types.
	 *
	 * @since 1.8.0
	 */
	const OPTION = 'wp_pigeon_content_feed';

	/**
	 * The option holding deleted posts: post ID => GMT time it was deleted.
	 *
	 * @since 1.8.0
	 */
	const DELETED_OPTION = 'wp_pigeon_content_feed_deleted';

	/**
	 * Post meta stamped with the GMT time of the post's last status change.
	 *
	 * @since 1.8.0
	 */
	const CHANGED_META = '_pigeon_feed_changed';

	/**
	 * REST namespace.
	 *
	 * @since 1.8.0
	 */
	const REST_NAMESPACE = 'pigeon/v1';

	/**
	 * Deleted posts are reported for this long. A reader slower than this misses deletions.
	 *
	 * @since 1.8.0
	 */
	const DELETED_KEEP = 180 * DAY_IN_SECONDS;

	/**
	 * At most this many deleted posts are kept, newest first.
	 *
	 * @since 1.8.0
	 */
	const DELETED_MAX = 5000;

	/**
	 * Default and largest page size.
	 *
	 * @since 1.8.0
	 */
	const PER_PAGE     = 50;
	const PER_PAGE_MAX = 100;

	/**
	 * Changes are served once they are this many seconds old, so a post saved in the second a
	 * page was read can't fall behind its cursor.
	 *
	 * @since 1.8.0
	 */
	const SETTLE = 5;

	/**
	 * Cursor times: GMT, MySQL format; the beginning of time.
	 *
	 * @since 1.8.0
	 */
	const CURSOR_FORMAT    = 'Y-m-d H:i:s';
	const CURSOR_BEGINNING = '0000-00-00 00:00:00';

	/**
	 * Hooks.
	 *
	 * @since 1.8.0
	 *
	 * @return void
	 */
	public function hooks() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );

		// Change tracking only while the feed is on: a site that never uses it writes nothing. Pigeon
		// starts with a full import, so turning the feed on later misses nothing; posts deleted while
		// it was off are caught by starting Pigeon's import over.
		$settings = self::get_settings();

		if ( ! empty( $settings['enabled'] ) ) {
			add_action( 'transition_post_status', array( $this, 'stamp_status_change' ), 10, 3 );
			add_action( 'before_delete_post', array( $this, 'record_deleted' ), 10, 2 );
		}

		// After Settings registers the page's own sections, so this one comes last.
		add_action( 'admin_menu', array( $this, 'register_settings' ), 20 );
	}

	/**
	 * The feed settings, with defaults.
	 *
	 * @since 1.8.0
	 *
	 * @return array
	 */
	public static function get_settings() {
		$settings = get_option( self::OPTION );

		return wp_parse_args(
			is_array( $settings ) ? $settings : array(),
			array(
				'enabled'    => 0,
				'key'        => '',
				'post_types' => array( 'post' ),
			)
		);
	}

	/**
	 * The post types the feed serves: the chosen ones that still exist.
	 *
	 * @since 1.8.0
	 *
	 * @return array
	 */
	public static function get_post_types() {
		$settings = self::get_settings();

		return array_values( array_filter( (array) $settings['post_types'], 'post_type_exists' ) );
	}

	/**
	 * Stamp a post's status change, so the feed reports it.
	 *
	 * @since 1.8.0
	 *
	 * @param string   $new_status The new status.
	 * @param string   $old_status The old status.
	 * @param \WP_Post $post       The post.
	 *
	 * @return void
	 */
	public function stamp_status_change( $new_status, $old_status, $post ) {
		if ( $new_status === $old_status || in_array( $post->post_type, array( 'revision', 'nav_menu_item', 'attachment' ), true ) ) {
			return;
		}

		if ( 'auto-draft' === $new_status ) {
			return;
		}

		update_post_meta( $post->ID, self::CHANGED_META, gmdate( self::CURSOR_FORMAT ) );
	}

	/**
	 * Remember a deleted post, so the feed can report it.
	 *
	 * @since 1.8.0
	 *
	 * @param int           $post_id The post ID.
	 * @param \WP_Post|null $post    The post (WordPress 5.5+).
	 *
	 * @return void
	 */
	public function record_deleted( $post_id, $post = null ) {
		$post = $post ? $post : get_post( $post_id );

		if ( ! $post || ! in_array( $post->post_type, self::get_post_types(), true ) ) {
			return;
		}

		$deleted = get_option( self::DELETED_OPTION );
		$deleted = is_array( $deleted ) ? $deleted : array();

		$deleted[ (int) $post_id ] = gmdate( self::CURSOR_FORMAT );

		// Drop the old ones, then keep the newest DELETED_MAX.
		$cutoff  = gmdate( self::CURSOR_FORMAT, time() - self::DELETED_KEEP );
		$deleted = array_filter(
			$deleted,
			function ( $when ) use ( $cutoff ) {
				return $when >= $cutoff;
			}
		);
		arsort( $deleted );
		$deleted = array_slice( $deleted, 0, self::DELETED_MAX, true );

		update_option( self::DELETED_OPTION, $deleted, false );
	}

	/**
	 * Register the REST routes.
	 *
	 * @since 1.8.0
	 *
	 * @return void
	 */
	public function register_routes() {
		$range = array(
			'published_after'  => array(
				'description'       => 'Only posts published at or after this GMT date (Y-m-d or Y-m-d H:i:s).',
				'type'              => 'string',
				'default'           => '',
				'validate_callback' => array( $this, 'validate_date' ),
			),
			'published_before' => array(
				'description'       => 'Only posts published before this GMT date (Y-m-d or Y-m-d H:i:s).',
				'type'              => 'string',
				'default'           => '',
				'validate_callback' => array( $this, 'validate_date' ),
			),
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/content',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_content' ),
				'permission_callback' => array( $this, 'check_key' ),
				'args'                => $range + array(
					'order'    => array(
						'description' => 'changed: oldest change first, for keeping up to date (since + after). newest or oldest: published posts by publish date, for a first import (cursor).',
						'type'        => 'string',
						'default'     => 'changed',
						'enum'        => array( 'changed', 'newest', 'oldest' ),
					),
					'since'    => array(
						'description'       => 'order=changed: return posts changed after this GMT time (Y-m-d H:i:s). Leave out to start from the beginning.',
						'type'              => 'string',
						'default'           => '',
						'validate_callback' => array( $this, 'validate_time' ),
					),
					'after'    => array(
						'description' => 'order=changed, with since: of the posts changed exactly at since, return those with a higher ID.',
						'type'        => 'integer',
						'default'     => 0,
						'minimum'     => 0,
					),
					'cursor'   => array(
						'description'       => 'order=newest|oldest: the "next" cursor of the previous page. Leave out to start.',
						'type'              => 'string',
						'default'           => '',
						'validate_callback' => array( $this, 'validate_cursor' ),
					),
					'per_page' => array(
						'type'    => 'integer',
						'default' => self::PER_PAGE,
						'minimum' => 1,
						'maximum' => self::PER_PAGE_MAX,
					),
					'include'  => array(
						'description' => 'Comma-separated post IDs: return just these, ignoring the cursor and the date range.',
						'type'        => 'string',
						'default'     => '',
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/content/info',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_info' ),
				'permission_callback' => array( $this, 'check_key' ),
				'args'                => $range,
			)
		);
	}

	/**
	 * Validate a cursor time.
	 *
	 * @since 1.8.0
	 *
	 * @param string $value The value.
	 *
	 * @return bool
	 */
	public function validate_time( $value ) {
		return '' === $value || (bool) preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value );
	}

	/**
	 * Validate a date limit: a day or a time.
	 *
	 * @since 1.8.0
	 *
	 * @param string $value The value.
	 *
	 * @return bool
	 */
	public function validate_date( $value ) {
		return '' === $value || (bool) preg_match( '/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}:\d{2})?$/', $value );
	}

	/**
	 * Validate a publish-date cursor: "Y-m-d H:i:s|ID".
	 *
	 * @since 1.8.0
	 *
	 * @param string $value The value.
	 *
	 * @return bool
	 */
	public function validate_cursor( $value ) {
		return '' === $value || (bool) preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\|\d+$/', $value );
	}

	/**
	 * Allow a request only when the feed is on and it carries the key.
	 *
	 * @since 1.8.0
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return true|\WP_Error
	 */
	public function check_key( $request ) {
		$settings = self::get_settings();

		if ( empty( $settings['enabled'] ) || '' === $settings['key'] ) {
			return new \WP_Error( 'pigeon_feed_off', __( 'The Pigeon content feed is turned off.', 'pigeon' ), array( 'status' => 403 ) );
		}

		$given = (string) $request->get_header( 'x_pigeon_key' );

		if ( '' === $given && preg_match( '/^Bearer\s+(\S+)$/i', (string) $request->get_header( 'authorization' ), $match ) ) {
			$given = $match[1];
		}

		if ( '' === $given || ! hash_equals( $settings['key'], $given ) ) {
			return new \WP_Error( 'pigeon_feed_key', __( 'Missing or wrong Pigeon content feed key.', 'pigeon' ), array( 'status' => 401 ) );
		}

		return true;
	}

	/**
	 * A response no cache may store: it carries content a key unlocked.
	 *
	 * @since 1.8.0
	 *
	 * @param array $data The response data.
	 *
	 * @return \WP_REST_Response
	 */
	protected function private_response( $data ) {
		$response = new \WP_REST_Response( $data );
		$response->header( 'Cache-Control', 'no-store, private, max-age=0' );

		return $response;
	}

	/**
	 * The request's date range as SQL on p.post_date_gmt, adding its values to $args.
	 *
	 * @since 1.8.0
	 *
	 * @param \WP_REST_Request $request The request.
	 * @param array            $args    Prepare arguments, added to.
	 *
	 * @return string " AND ..." or "".
	 */
	protected function range_sql( $request, &$args ) {
		$sql = '';

		foreach ( array(
			'published_after'  => '>=',
			'published_before' => '<',
		) as $param => $operator ) {
			$value = (string) $request[ $param ];

			if ( '' !== $value ) {
				$sql   .= " AND p.post_date_gmt {$operator} %s";
				$args[] = strlen( $value ) === 10 ? $value . ' 00:00:00' : $value;
			}
		}

		return $sql;
	}

	/**
	 * SQL for the post types served, adding them to $args; NULL when there are none.
	 *
	 * @since 1.8.0
	 *
	 * @param array $args Prepare arguments, added to.
	 *
	 * @return string|null
	 */
	protected function type_sql( &$args ) {
		$post_types = self::get_post_types();

		if ( ! $post_types ) {
			return null;
		}

		$args = array_merge( $args, $post_types );

		return 'p.post_type IN (' . implode( ',', array_fill( 0, count( $post_types ), '%s' ) ) . ')';
	}

	/**
	 * Site details and counts, for a connection test. "in_range" counts the published posts in the
	 * request's date range and gives their oldest and newest publish dates.
	 *
	 * @since 1.8.0
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_info( $request ) {
		global $wpdb;

		$counts = array();

		foreach ( self::get_post_types() as $post_type ) {
			$count                = wp_count_posts( $post_type );
			$counts[ $post_type ] = isset( $count->publish ) ? (int) $count->publish : 0;
		}

		$in_range = array(
			'count'  => 0,
			'oldest' => null,
			'newest' => null,
		);
		$args     = array();
		$type_sql = $this->type_sql( $args );

		if ( $type_sql ) {
			$range_sql = $this->range_sql( $request, $args );

			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			$row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT COUNT(*) AS count, MIN( p.post_date_gmt ) AS oldest, MAX( p.post_date_gmt ) AS newest
					FROM {$wpdb->posts} p
					WHERE {$type_sql} AND p.post_status = 'publish' AND p.post_password = ''{$range_sql}",
					$args
				)
			);
			// phpcs:enable

			if ( $row ) {
				$in_range = array(
					'count'  => (int) $row->count,
					'oldest' => $row->oldest,
					'newest' => $row->newest,
				);
			}
		}

		return $this->private_response(
			array(
				'name'           => html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ),
				'url'            => home_url( '/' ),
				'plugin_version' => PIGEONWP_VERSION,
				'post_types'     => self::get_post_types(),
				'published'      => $counts,
				'in_range'       => $in_range,
				'time'           => gmdate( self::CURSOR_FORMAT ),
			)
		);
	}

	/**
	 * One page of posts.
	 *
	 * With order=changed (the default) it keeps a copy up to date: oldest change first. A post that
	 * is published and not password protected comes with its content ("available": true); any
	 * other status comes as a stub, meaning "remove it if you have it". Each page also lists the
	 * posts deleted after since. Ask for the next page with "next" (since + after) until it is
	 * null; keep the last cursor and start from it next time.
	 *
	 * With order=newest|oldest it is a first import: published posts only, by publish date, with
	 * "next" as a cursor. Note the time it started and switch to order=changed from there when
	 * it ends, so nothing changed during it is missed.
	 *
	 * published_after and published_before limit both.
	 *
	 * @since 1.8.0
	 *
	 * @param \WP_REST_Request $request The request.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_content( $request ) {
		$include  = array_filter( array_map( 'absint', explode( ',', (string) $request['include'] ) ) );
		$since    = '' !== (string) $request['since'] ? (string) $request['since'] : self::CURSOR_BEGINNING;
		$order    = (string) $request['order'];
		$per_page = (int) $request['per_page'];
		$next     = null;

		if ( $include ) {
			$rows = $this->changed_rows( $request, $include, '', 0, count( $include ) );
		} elseif ( 'changed' === $order ) {
			$rows = $this->changed_rows( $request, array(), $since, (int) $request['after'], $per_page );
		} else {
			$rows = $this->published_rows( $request, $order, (string) $request['cursor'], $per_page );
		}

		$items = array();

		foreach ( $rows as $row ) {
			$post = get_post( (int) $row->ID );

			if ( $post ) {
				$items[] = $this->format_post( $post, $row->changed );
			}
		}

		// The last post's cursor, while a full page came back.
		if ( ! $include && count( $rows ) === $per_page ) {
			$last = end( $rows );
			$next = 'changed' === $order ? array(
				'since' => $last->changed,
				'after' => (int) $last->ID,
			) : array(
				'cursor' => $last->published . '|' . (int) $last->ID,
			);
		}

		return $this->private_response(
			array(
				'order'   => $include ? 'include' : $order,
				'items'   => $items,
				'deleted' => ( $include || 'changed' !== $order ) ? array() : $this->deleted_since( $since ),
				'next'    => $next,
				'time'    => gmdate( self::CURSOR_FORMAT ),
			)
		);
	}

	/**
	 * The change-time expression: the later of post_modified_gmt and the status-change stamp.
	 *
	 * @since 1.8.0
	 *
	 * @return string
	 */
	protected function changed_sql() {
		return "GREATEST( CAST( p.post_modified_gmt AS CHAR ), COALESCE( m.meta_value, '" . self::CURSOR_BEGINNING . "' ) )";
	}

	/**
	 * Post IDs and change times, oldest change first: the given IDs, or those after the cursor
	 * and in the request's date range.
	 *
	 * @since 1.8.0
	 *
	 * @param \WP_REST_Request $request  The request (its date range).
	 * @param array            $post_ids Post IDs to return instead of using the cursor.
	 * @param string           $since    Cursor: changed after this GMT time...
	 * @param int              $after    ...or exactly at it with a higher ID.
	 * @param int              $limit    The most rows to return.
	 *
	 * @return array Rows with ID and changed.
	 */
	protected function changed_rows( $request, $post_ids, $since, $after, $limit ) {
		global $wpdb;

		$changed  = $this->changed_sql();
		$args     = array( self::CHANGED_META );
		$type_sql = $this->type_sql( $args );

		if ( ! $type_sql ) {
			return array();
		}

		if ( $post_ids ) {
			$cursor_sql = 'p.ID IN (' . implode( ',', array_fill( 0, count( $post_ids ), '%d' ) ) . ')';
			$args       = array_merge( $args, $post_ids );
		} else {
			// Settled changes only: a new scheduled post's post_modified is its future publish
			// time, and a post saved this very second may not be the last one saved in it.
			$cursor_sql  = "( {$changed} > %s OR ( {$changed} = %s AND p.ID > %d ) ) AND {$changed} <= %s";
			$args        = array_merge( $args, array( $since, $since, $after, gmdate( self::CURSOR_FORMAT, time() - self::SETTLE ) ) );
			$cursor_sql .= $this->range_sql( $request, $args );
		}

		$args[] = $limit;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, {$changed} AS changed
				FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				WHERE {$type_sql}
					AND p.post_status NOT IN ( 'auto-draft', 'inherit' )
					AND {$cursor_sql}
				ORDER BY changed ASC, p.ID ASC
				LIMIT %d",
				$args
			)
		);
		// phpcs:enable
	}

	/**
	 * Published posts by publish date, newest or oldest first, after a cursor ("date|ID") and in
	 * the request's date range.
	 *
	 * @since 1.8.0
	 *
	 * @param \WP_REST_Request $request The request (its date range).
	 * @param string           $order   newest or oldest.
	 * @param string           $cursor  The previous page's last "published|ID", or "".
	 * @param int              $limit   The most rows to return.
	 *
	 * @return array Rows with ID, published and changed.
	 */
	protected function published_rows( $request, $order, $cursor, $limit ) {
		global $wpdb;

		$changed  = $this->changed_sql();
		$args     = array( self::CHANGED_META );
		$type_sql = $this->type_sql( $args );

		if ( ! $type_sql ) {
			return array();
		}

		$where = $type_sql . " AND p.post_status = 'publish' AND p.post_password = ''" . $this->range_sql( $request, $args );
		$dir   = 'newest' === $order ? 'DESC' : 'ASC';

		if ( '' !== $cursor ) {
			list( $date, $id ) = explode( '|', $cursor );

			$op     = 'newest' === $order ? '<' : '>';
			$where .= " AND ( p.post_date_gmt {$op} %s OR ( p.post_date_gmt = %s AND p.ID {$op} %d ) )";
			$args   = array_merge( $args, array( $date, $date, (int) $id ) );
		}

		$args[] = $limit;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, CAST( p.post_date_gmt AS CHAR ) AS published, {$changed} AS changed
				FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				WHERE {$where}
				ORDER BY p.post_date_gmt {$dir}, p.ID {$dir}
				LIMIT %d",
				$args
			)
		);
		// phpcs:enable
	}

	/**
	 * Posts deleted after a GMT time.
	 *
	 * @since 1.8.0
	 *
	 * @param string $since The GMT time.
	 *
	 * @return array Each with id and deleted (GMT time).
	 */
	protected function deleted_since( $since ) {
		$stored  = get_option( self::DELETED_OPTION );
		$deleted = array();

		foreach ( is_array( $stored ) ? $stored : array() as $post_id => $when ) {
			if ( $when > $since ) {
				$deleted[] = array(
					'id'      => (int) $post_id,
					'deleted' => $when,
				);
			}
		}

		return $deleted;
	}

	/**
	 * One post as the feed gives it.
	 *
	 * @since 1.8.0
	 *
	 * @param \WP_Post $post    The post.
	 * @param string   $changed Its change time (GMT).
	 *
	 * @return array
	 */
	protected function format_post( $post, $changed ) {
		$item = array(
			'id'        => (int) $post->ID,
			'type'      => $post->post_type,
			'status'    => $post->post_status,
			'changed'   => $changed,
			'available' => 'publish' === $post->post_status && '' === $post->post_password,
		);

		if ( ! $item['available'] ) {
			return $item;
		}

		$author = get_userdata( (int) $post->post_author );
		$image  = get_the_post_thumbnail_url( $post, 'full' );

		return $item + array(
			'url'        => get_permalink( $post ),
			'title'      => $this->plain( get_the_title( $post ) ),
			'excerpt'    => $this->plain( $post->post_excerpt ),
			'content'    => $this->render_content( $post ),
			'published'  => $post->post_date_gmt,
			'modified'   => $post->post_modified_gmt,
			'author'     => $author ? $author->display_name : '',
			'categories' => $this->terms( $post, 'category' ),
			'tags'       => $this->terms( $post, 'post_tag' ),
			'image'      => $image ? $image : '',
			'access'     => array( 'rules', 'free', 'restricted' )[ Access_Tags::get_access( $post->ID ) ] ?? 'rules',
		);
	}

	/**
	 * A post's content as the site renders it, minus scripts, styles and Pigeon's wrappers.
	 *
	 * @since 1.8.0
	 *
	 * @param \WP_Post $post The post.
	 *
	 * @return string
	 */
	protected function render_content( $post ) {
		global $wp_query;

		// Blocks, shortcodes and the_content filters expect the post to be the current one.
		$previous_post   = isset( $GLOBALS['post'] ) ? $GLOBALS['post'] : null;
		$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $post );

		$protect  = Bootstrap::get_instance()->get_container( 'protect' );
		$filtered = $protect && has_filter( 'the_content', array( $protect, 'inject_divs' ) );

		if ( $filtered ) {
			remove_filter( 'the_content', array( $protect, 'inject_divs' ) );
		}

		$content = apply_filters( 'the_content', $post->post_content ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

		if ( $filtered ) {
			add_filter( 'the_content', array( $protect, 'inject_divs' ) );
		}

		$GLOBALS['post'] = $previous_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		if ( $previous_post ) {
			setup_postdata( $previous_post );
		} elseif ( $wp_query ) {
			wp_reset_postdata();
		}

		$content = preg_replace( '#<(script|style|noscript)\b[^>]*>.*?</\1>#is', '', $content );
		$content = preg_replace( '#<!--.*?-->#s', '', $content );

		return trim( $content );
	}

	/**
	 * A post's terms in one taxonomy, without Pigeon's reserved tags.
	 *
	 * @since 1.8.0
	 *
	 * @param \WP_Post $post     The post.
	 * @param string   $taxonomy The taxonomy.
	 *
	 * @return array
	 */
	protected function terms( $post, $taxonomy ) {
		$terms = get_the_terms( $post, $taxonomy );

		if ( ! is_array( $terms ) ) {
			return array();
		}

		$out = array();

		foreach ( $terms as $term ) {
			if ( 'post_tag' === $taxonomy && Access_Tags::is_reserved_term( $term->term_id ) ) {
				continue;
			}

			$out[] = array(
				'id'   => (int) $term->term_id,
				'name' => $this->plain( $term->name ),
				'slug' => $term->slug,
			);
		}

		return $out;
	}

	/**
	 * Plain text from a title, excerpt or term name.
	 *
	 * @since 1.8.0
	 *
	 * @param string $text The text.
	 *
	 * @return string
	 */
	protected function plain( $text ) {
		return trim( html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * Register the settings section on the Pigeon settings page.
	 *
	 * @since 1.8.0
	 *
	 * @return void
	 */
	public function register_settings() {
		register_setting( 'plugin_options', self::OPTION, array( 'sanitize_callback' => array( $this, 'sanitize_settings' ) ) );

		$settings = get_plugin_settings();

		// Settings shows only its setup instructions until a subdomain is saved.
		if ( empty( $settings['pigeon_subdomain'] ) && empty( $_GET['configure'] ) ) { // @phpcs:ignore
			return;
		}

		add_settings_section(
			'settings_section_content_feed',
			__( 'Pigeon AI', 'pigeon' ),
			array( $this, 'settings_section_callback' ),
			'plugin_options'
		);

		add_settings_field( 'pigeon_feed_enabled', __( 'Content Feed', 'pigeon' ), array( $this, 'render_enabled' ), 'plugin_options', 'settings_section_content_feed' );
		add_settings_field( 'pigeon_feed_post_types', __( 'Feed Post Types', 'pigeon' ), array( $this, 'render_post_types' ), 'plugin_options', 'settings_section_content_feed' );
		add_settings_field( 'pigeon_feed_connection', __( 'Connection Details', 'pigeon' ), array( $this, 'render_connection' ), 'plugin_options', 'settings_section_content_feed' );
	}

	/**
	 * Section intro.
	 *
	 * @since 1.8.0
	 *
	 * @return void
	 */
	public function settings_section_callback() {
		echo '<p>' . esc_html__( 'Lets your Pigeon AI service read your published articles, so readers can ask questions about them. It answers only requests carrying the key below.', 'pigeon' ) . '</p>';
	}

	/**
	 * Keep the key out of the form: create it when the feed is first turned on, replace it on request.
	 *
	 * @since 1.8.0
	 *
	 * @param mixed $value The submitted settings.
	 *
	 * @return array
	 */
	public function sanitize_settings( $value ) {
		$current = self::get_settings();
		$value   = is_array( $value ) ? $value : array();

		$clean = array(
			'enabled'    => empty( $value['enabled'] ) ? 0 : 1,
			'key'        => $current['key'],
			'post_types' => isset( $value['post_types'] ) ? array_values( array_filter( array_map( 'sanitize_key', (array) $value['post_types'] ), 'post_type_exists' ) ) : $current['post_types'],
		);

		if ( ( $clean['enabled'] && '' === $clean['key'] ) || ! empty( $value['new_key'] ) ) {
			$clean['key'] = wp_generate_password( 40, false );
		}

		return $clean;
	}

	/**
	 * On/off field.
	 *
	 * @since 1.8.0
	 *
	 * @return void
	 */
	public function render_enabled() {
		$settings = self::get_settings();
		?>
		<input type="radio" id="pigeon_feed_enabled" name="<?php echo esc_attr( self::OPTION ); ?>[enabled]" value="1"<?php checked( 1, (int) $settings['enabled'] ); ?> />
		<label for="pigeon_feed_enabled"><?php esc_html_e( 'Enabled', 'pigeon' ); ?></label><br />
		<input type="radio" id="pigeon_feed_disabled" name="<?php echo esc_attr( self::OPTION ); ?>[enabled]" value="0"<?php checked( 0, (int) $settings['enabled'] ); ?> />
		<label for="pigeon_feed_disabled"><?php esc_html_e( 'Disabled', 'pigeon' ); ?></label>
		<p class="description"><?php esc_html_e( 'Turn this on when Pigeon sets up your AI service. Pigeon reads new and updated articles from it every few minutes.', 'pigeon' ); ?></p>
		<?php
	}

	/**
	 * Post types field.
	 *
	 * @since 1.8.0
	 *
	 * @return void
	 */
	public function render_post_types() {
		$settings   = self::get_settings();
		$post_types = get_post_types( array( 'public' => true ), 'objects' );

		unset( $post_types['attachment'] );

		foreach ( $post_types as $post_type ) {
			?>
			<label style="display:block">
				<input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[post_types][]" value="<?php echo esc_attr( $post_type->name ); ?>"<?php checked( in_array( $post_type->name, (array) $settings['post_types'], true ) ); ?> />
				<?php echo esc_html( $post_type->labels->name ); ?>
			</label>
			<?php
		}
		?>
		<input type="hidden" name="<?php echo esc_attr( self::OPTION ); ?>[post_types][]" value="" />
		<p class="description"><?php esc_html_e( 'The content Pigeon AI may read. Usually just Posts.', 'pigeon' ); ?></p>
		<?php
	}

	/**
	 * Feed URL and key, for Pigeon's AI settings.
	 *
	 * @since 1.8.0
	 *
	 * @return void
	 */
	public function render_connection() {
		$settings = self::get_settings();

		if ( '' === $settings['key'] ) {
			echo '<p class="description">' . esc_html__( 'Turn the feed on and save to create a key.', 'pigeon' ) . '</p>';
			return;
		}
		?>
		<p><label><?php esc_html_e( 'Feed URL', 'pigeon' ); ?><br />
			<input type="text" class="large-text code" readonly value="<?php echo esc_attr( rest_url( self::REST_NAMESPACE . '/content' ) ); ?>" onfocus="this.select()" /></label></p>
		<p><label><?php esc_html_e( 'Key', 'pigeon' ); ?><br />
			<input type="text" class="large-text code" readonly value="<?php echo esc_attr( $settings['key'] ); ?>" onfocus="this.select()" /></label></p>
		<p><label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[new_key]" value="1" /> <?php esc_html_e( 'Make a new key when I save (the old one stops working)', 'pigeon' ); ?></label></p>
		<p class="description"><?php esc_html_e( 'Enter these in Pigeon under AI > Settings, or send them to Pigeon support. Keep the key private: it unlocks every article, including subscriber-only ones.', 'pigeon' ); ?></p>
		<?php
	}
}
