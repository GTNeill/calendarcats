<?php
/**
 * Find calendar sources on a web page.
 *
 * Admins used to have to know which URL to paste into which feed box. This
 * takes any page URL (an organisation's "/events" page, say), looks for the
 * things the plugin can actually read, and checks each one really works
 * before offering it:
 *
 *   ics          .ics / webcal: links, Google Calendar embeds and ids,
 *                Tribe Events "?ical=1"
 *   squarespace  an events collection whose "?format=json" returns events
 *   rss          an events RSS feed (only "verified" when item titles carry
 *                dates, which is what the RSS connector needs)
 *
 * Not every page will have something usable, and that is expected. The aim is
 * that the ones that do are one click away, and the ones that don't say why.
 *
 * The extraction and checking methods are pure (text in, data out) so they can
 * be tested without WordPress or a network. Only fetch() talks to WordPress.
 *
 * @package CalendarCats
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Calendar-source discovery.
 */
class WPCC_Discover {

	const MAX_PROBES = 12;

	/** Seconds after which no further probes are started. */
	const TIME_BUDGET = 20;

	const GENERIC_TITLE = '/^(home|events?|calendar|upcoming events?|event calendar|community calendar|what\'?s on|welcome)$/i';

	const EVENTISH = '/event|calendar|happening|whats-?on/i';

	/* ── Small helpers ───────────────────────────────────────────────── */

	/**
	 * Decode the handful of entities that turn up in attribute values.
	 *
	 * @param string $s Raw attribute text.
	 * @return string
	 */
	public static function decode_entities( $s ) {
		$s = preg_replace( '/&#0*39;|&apos;/i', "'", $s );
		$s = preg_replace( '/&#x2f;/i', '/', $s );
		$s = preg_replace( '/&#0*38;/', '&', $s );
		return str_ireplace(
			array( '&lt;', '&gt;', '&quot;', '&amp;' ),
			array( '<', '>', '"', '&' ),
			$s
		);
	}

	/**
	 * Percent-decode without failing on malformed input.
	 *
	 * @param string $s Text.
	 * @return string
	 */
	protected static function safe_decode( $s ) {
		return rawurldecode( $s );
	}

	/**
	 * Attributes of one start tag, lowercase-keyed.
	 *
	 * @param string $tag Start tag source.
	 * @return array<string,string>
	 */
	public static function attrs_of( $tag ) {
		$out = array();
		if ( preg_match_all( '/([a-zA-Z_:][\w:.-]*)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/', $tag, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $row ) {
				$val = '';
				foreach ( array( 2, 3, 4 ) as $i ) {
					if ( isset( $row[ $i ] ) && '' !== $row[ $i ] ) {
						$val = $row[ $i ];
						break;
					}
				}
				$out[ strtolower( $row[1] ) ] = self::decode_entities( $val );
			}
		}
		return $out;
	}

	/**
	 * Split an absolute http(s) URL into parts. Null when it isn't one.
	 *
	 * @param string $url URL.
	 * @return array|null scheme, host (lowercase, with :port if any), path, query.
	 */
	protected static function split_url( $url ) {
		if ( ! preg_match( '#^(https?)://([^/?\#]+)([^?\#]*)(?:\?([^\#]*))?(?:\#.*)?$#i', $url, $m ) ) {
			return null;
		}
		$host = strtolower( $m[2] );
		// Drop credentials: they have no place in a feed URL.
		if ( false !== strpos( $host, '@' ) ) {
			$host = substr( $host, strrpos( $host, '@' ) + 1 );
		}
		if ( '' === $host ) {
			return null;
		}
		return array(
			'scheme' => strtolower( $m[1] ),
			'host'   => $host,
			'path'   => '' === $m[3] ? '/' : $m[3],
			'query'  => isset( $m[4] ) ? $m[4] : '',
		);
	}

	/**
	 * Collapse "." and ".." segments.
	 *
	 * @param string $path Absolute path.
	 * @return string
	 */
	protected static function normalize_path( $path ) {
		$out = array();
		$seg = explode( '/', $path );
		$n   = count( $seg );
		foreach ( $seg as $i => $s ) {
			if ( '..' === $s ) {
				if ( count( $out ) > 1 ) {
					array_pop( $out );
				}
				if ( $i === $n - 1 ) {
					$out[] = '';
				}
			} elseif ( '.' === $s ) {
				if ( $i === $n - 1 ) {
					$out[] = '';
				}
			} else {
				$out[] = $s;
			}
		}
		$joined = implode( '/', $out );
		return '' === $joined || '/' !== $joined[0] ? '/' . ltrim( $joined, '/' ) : $joined;
	}

	/**
	 * Resolve a link against the page; webcal: becomes https:. "" for anything unusable.
	 *
	 * @param string $raw  Link as written in the page.
	 * @param string $base Page URL.
	 * @return string
	 */
	public static function resolve_url( $raw, $base ) {
		$r = trim( (string) $raw );
		if ( '' === $r || '#' === $r[0] || preg_match( '/^(javascript|mailto|tel|data):/i', $r ) ) {
			return '';
		}
		$r = preg_replace( '/^webcals?:/i', 'https:', $r );
		$b = self::split_url( $base );
		if ( null === $b ) {
			return '';
		}

		if ( preg_match( '#^https?://#i', $r ) ) {
			$u = self::split_url( $r );
		} elseif ( 0 === strpos( $r, '//' ) ) {
			$u = self::split_url( $b['scheme'] . ':' . $r );
		} elseif ( preg_match( '/^[a-z][a-z0-9+.-]*:/i', $r ) ) {
			return ''; // Some other scheme.
		} elseif ( '/' === $r[0] ) {
			$u = self::split_url( $b['scheme'] . '://' . $b['host'] . $r );
		} elseif ( '?' === $r[0] ) {
			$u = self::split_url( $b['scheme'] . '://' . $b['host'] . $b['path'] . $r );
		} else {
			$dir = substr( $b['path'], 0, (int) strrpos( $b['path'], '/' ) + 1 );
			$u   = self::split_url( $b['scheme'] . '://' . $b['host'] . $dir . $r );
		}
		if ( null === $u ) {
			return '';
		}
		$path = self::normalize_path( $u['path'] );
		return $u['scheme'] . '://' . $u['host'] . $path . ( '' !== $u['query'] ? '?' . $u['query'] : '' );
	}

	/**
	 * Strip the query and hash: the form a Squarespace collection URL is stored in.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function strip_query( $url ) {
		$u = self::split_url( $url );
		if ( null === $u ) {
			return $url;
		}
		return $u['scheme'] . '://' . $u['host'] . $u['path'];
	}

	/**
	 * Keep a name safe for the pipe-delimited line format.
	 *
	 * @param string $s Name.
	 * @return string
	 */
	public static function clean_name( $s ) {
		$s = preg_replace( '/[|\r\n]+/', ' ', (string) $s );
		$s = trim( preg_replace( '/\s+/', ' ', $s ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, 80 ) : substr( $s, 0, 80 );
	}

	/**
	 * Best guess at the organisation's name from og:site_name or <title>.
	 *
	 * @param string $html     Page HTML.
	 * @param string $page_url Page URL.
	 * @return string
	 */
	public static function guess_site_name( $html, $page_url ) {
		if ( preg_match( '/<meta[^>]+property=["\']og:site_name["\'][^>]*>/i', $html, $m )
			|| preg_match( '/<meta[^>]+name=["\']application-name["\'][^>]*>/i', $html, $m ) ) {
			$a = self::attrs_of( $m[0] );
			if ( ! empty( $a['content'] ) && '' !== trim( $a['content'] ) ) {
				return self::clean_name( $a['content'] );
			}
		}
		if ( preg_match( '#<title[^>]*>(.*?)</title>#is', $html, $t ) ) {
			$parts = preg_split(
				'/\s+[|\x{2013}\x{2014}\x{2022}\x{00b7}-]\s+|\s*[|\x{2013}\x{2014}\x{2022}\x{00b7}]\s*/u',
				self::decode_entities( $t[1] )
			);
			if ( is_array( $parts ) ) {
				foreach ( $parts as $p ) {
					$p = trim( $p );
					if ( '' !== $p && ! preg_match( self::GENERIC_TITLE, $p ) ) {
						return self::clean_name( $p );
					}
				}
			}
		}
		$u = self::split_url( $page_url );
		if ( null !== $u ) {
			return self::clean_name( preg_replace( '/^www\./i', '', preg_replace( '/:\d+$/', '', $u['host'] ) ) );
		}
		return 'Events';
	}

	/* ── Google Calendar ─────────────────────────────────────────────── */

	/**
	 * Calendar ids referenced by one URL: an /ical/<id>/ path, or src= / cid= parameters.
	 *
	 * @param string $url URL.
	 * @return string[]
	 */
	public static function gcal_ids_from_url( $url ) {
		$u = self::split_url( $url );
		if ( null === $u || ! preg_match( '/(^|\.)calendar\.google\.com(:\d+)?$/i', $u['host'] ) ) {
			return array();
		}
		$ids = array();
		if ( preg_match( '#^/calendar/ical/([^/]+)/#i', $u['path'], $m ) ) {
			$ids[] = self::safe_decode( $m[1] );
		}
		if ( '' !== $u['query'] ) {
			foreach ( explode( '&', $u['query'] ) as $pair ) {
				$kv  = explode( '=', $pair, 2 );
				$key = strtolower( urldecode( $kv[0] ) );
				if ( ( 'src' !== $key && 'cid' !== $key ) || ! isset( $kv[1] ) ) {
					continue;
				}
				$v = urldecode( $kv[1] );
				if ( false !== strpos( $v, '@' ) ) {
					$ids[] = $v;
					continue;
				}
				// Newer embeds base64-encode the id.
				$dec = base64_decode( strtr( $v, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
				if ( false === $dec ) {
					$dec = base64_decode( strtr( $v, '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( $v ) % 4 ) % 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
				}
				if ( is_string( $dec ) && preg_match( '/^[\w.+%-]+@[\w.-]+$/', $dec ) ) {
					$ids[] = $dec;
				}
			}
		}
		return $ids;
	}

	/* ── Extraction (pure) ───────────────────────────────────────────── */

	/**
	 * Candidate sources referenced by a page.
	 *
	 * @param string $html     Page HTML.
	 * @param string $page_url Page URL.
	 * @return array{siteName:string,candidates:array,eventLinks:string[],hints:array}
	 */
	public static function extract_candidates( $html, $page_url ) {
		$site_name  = self::guess_site_name( $html, $page_url );
		$candidates = array();
		$seen       = array();

		$add = function ( $c ) use ( &$candidates, &$seen ) {
			$key = $c['kind'] . ':' . strtolower( $c['value'] );
			if ( isset( $seen[ $key ] ) ) {
				return;
			}
			$seen[ $key ] = true;
			$candidates[] = $c;
		};
		$cand = function ( $kind, $value ) use ( $site_name, $page_url ) {
			return array(
				'kind'    => $kind,
				'value'   => $value,
				'name'    => $site_name,
				'pageUrl' => $page_url,
			);
		};
		$add_gcal = function ( $id ) use ( $add, $cand ) {
			$clean = trim( self::safe_decode( $id ) );
			if ( '' !== $clean ) {
				$add( $cand( 'ics', $clean ) );
			}
		};

		$event_links = array();
		$page        = self::split_url( $page_url );
		$page_host   = null === $page ? '' : $page['host'];

		if ( preg_match_all( '/<(a|link|iframe|embed|script)\b[^>]*>/i', $html, $tags, PREG_SET_ORDER ) ) {
			foreach ( $tags as $tm ) {
				$tag_name = strtolower( $tm[1] );
				$a        = self::attrs_of( $tm[0] );
				$raw      = isset( $a['href'] ) ? $a['href'] : ( isset( $a['src'] ) ? $a['src'] : ( isset( $a['data-src'] ) ? $a['data-src'] : '' ) );
				$url      = self::resolve_url( $raw, $page_url );
				if ( '' === $url ) {
					continue;
				}

				// Google Calendar: embeds, "add to Google Calendar" links, public iCal URLs.
				$gids = self::gcal_ids_from_url( $url );
				if ( $gids ) {
					foreach ( $gids as $id ) {
						$add_gcal( $id );
					}
					continue;
				}
				if ( in_array( $tag_name, array( 'script', 'iframe', 'embed' ), true ) ) {
					continue;
				}

				$u = self::split_url( $url );
				if ( null === $u ) {
					continue;
				}
				$path       = strtolower( $u['path'] );
				$search     = '' !== $u['query'] ? '?' . $u['query'] : '';
				$was_webcal = (bool) preg_match( '/^webcals?:/i', trim( $raw ) );

				// <link rel="alternate"> feeds.
				if ( 'link' === $tag_name ) {
					$rel  = isset( $a['rel'] ) ? strtolower( $a['rel'] ) : '';
					$type = isset( $a['type'] ) ? strtolower( $a['type'] ) : '';
					if ( false !== strpos( $rel, 'alternate' ) ) {
						if ( false !== strpos( $type, 'calendar' ) || '.ics' === substr( $path, -4 ) ) {
							$add( $cand( 'ics', $url ) );
						} elseif ( false !== strpos( $type, 'rss' ) || false !== strpos( $type, 'atom' ) ) {
							$label = ( isset( $a['title'] ) ? $a['title'] : '' ) . ' ' . $path;
							if ( preg_match( '/comment/i', $label ) ) {
								continue;
							}
							// A site-wide blog feed is not an events feed; only offer ones that say so.
							if ( preg_match( self::EVENTISH, $label ) ) {
								$add( $cand( 'rss', $url ) );
							}
						}
					}
					continue;
				}

				// <a href> calendar subscribe links.
				if ( $was_webcal || '.ics' === substr( $path, -4 ) || preg_match( '/[?&]ical=(1|true)\b/i', $search ) ) {
					$add( $cand( 'ics', $url ) );
					continue;
				}
				// <a href> to an events RSS feed.
				if ( preg_match( self::EVENTISH, $path ) && preg_match( '#(/rss/?$|\.rss$|/feed/?$|[?&]format=rss)#i', $path . $search ) ) {
					$add( $cand( 'rss', $url ) );
					continue;
				}
				// Same-site links to an events page, for Squarespace probing.
				if ( $u['host'] === $page_host && preg_match( '#^/(events?|calendar|whats-on|happenings|upcoming-events)(/|$)#i', $path ) ) {
					$event_links[] = self::strip_query( $url );
				}
			}
		}

		// Calendar ids buried in inline scripts/JSON, which the tag scan can't see.
		$flat = preg_replace( '/\\\\u0040|&#0*64;|&commat;/i', '@', $html );
		if ( preg_match_all( '/[A-Za-z0-9._%+-]+(?:@|%40)group\.calendar\.google\.com/i', $flat, $hits ) ) {
			foreach ( $hits[0] as $hit ) {
				$add_gcal( $hit );
			}
		}

		$lower = strtolower( $html );
		return array(
			'siteName'   => $site_name,
			'candidates' => $candidates,
			'eventLinks' => array_values( array_unique( $event_links ) ),
			'hints'      => array(
				'squarespace' => false !== strpos( $lower, 'static1.squarespace.com' )
					|| false !== strpos( $lower, 'squarespace_context' )
					|| false !== strpos( $lower, 'this is squarespace' ),
				'wildApricot' => false !== strpos( $lower, 'wildapricot' )
					|| false !== strpos( $lower, 'wa-theme' )
					|| false !== strpos( $lower, 'wa_dom' ),
				'tribe'       => false !== strpos( $lower, 'tribe-events' )
					|| false !== strpos( $lower, 'the-events-calendar' ),
			),
		);
	}

	/* ── Verification (pure) ─────────────────────────────────────────── */

	/**
	 * Is this text a usable iCalendar file?
	 *
	 * @param string $text Response body.
	 * @return array{ok:bool,note:string,name?:string}
	 */
	public static function check_ics( $text ) {
		if ( ! preg_match( '/BEGIN:VCALENDAR/i', $text ) ) {
			return array(
				'ok'   => false,
				'note' => 'Not a calendar file.',
			);
		}
		$n   = preg_match_all( '/^BEGIN:VEVENT/im', $text );
		$out = array(
			'ok'   => true,
			'note' => $n > 0
				? sprintf( 'Calendar feed with %d event%s.', $n, 1 === $n ? '' : 's' )
				: 'Calendar feed, but it has no events in it right now.',
		);
		if ( preg_match( '/^X-WR-CALNAME[^:\r\n]*:(.+)$/im', $text, $m ) ) {
			$name = self::clean_name( $m[1] );
			if ( '' !== $name ) {
				$out['name'] = $name;
			}
		}
		return $out;
	}

	/**
	 * Is this text an events RSS feed the RSS connector can use?
	 *
	 * @param string $text Response body.
	 * @return array{ok:bool,note:string}
	 */
	public static function check_rss( $text ) {
		if ( ! preg_match( '/<(rss|feed|rdf:RDF)\b/i', $text ) ) {
			return array(
				'ok'   => false,
				'note' => 'Not an RSS feed.',
			);
		}
		$items = WPCC_Connectors::parse_rss( $text );
		$total = count( $items );
		if ( 0 === $total ) {
			return array(
				'ok'   => false,
				'note' => preg_match( '/<entry\b/i', $text ) ? "Atom feeds aren't supported \xE2\x80\x94 only RSS." : 'Feed has no items.',
			);
		}
		$dated = 0;
		foreach ( $items as $item ) {
			$parsed = WPCC_Connectors::parse_title_date( $item['title'] );
			if ( '' !== $parsed['date'] ) {
				++$dated;
			}
		}
		$s = 1 === $total ? '' : 's';
		if ( 0 === $dated ) {
			return array(
				'ok'   => false,
				'note' => "Feed has $total item$s, but none carry an event date in the title. This looks like a news feed: items would appear on their publish date, not the event date.",
			);
		}
		return array(
			'ok'   => true,
			'note' => "RSS feed with $total item$s, $dated dated. Start time only \xE2\x80\x94 no end time or location.",
		);
	}

	/**
	 * Is this text a Squarespace events collection?
	 *
	 * @param string $text Response body.
	 * @return array{ok:bool,note:string}
	 */
	public static function check_squarespace( $text ) {
		$bad  = array(
			'ok'   => false,
			'note' => 'Not a Squarespace events collection.',
		);
		$data = json_decode( $text, true );
		if ( ! is_array( $data ) ) {
			return $bad;
		}
		$lists = array();
		foreach ( array( 'upcoming', 'past', 'items' ) as $k ) {
			if ( isset( $data[ $k ] ) && is_array( $data[ $k ] ) ) {
				$lists[ $k ] = $data[ $k ];
			}
		}
		if ( ! $lists ) {
			return $bad;
		}
		$has_start = function ( $i ) {
			return is_array( $i ) && isset( $i['startDate'] ) && ( is_int( $i['startDate'] ) || is_float( $i['startDate'] ) );
		};
		$events = 0;
		foreach ( $lists as $list ) {
			$events += count( array_filter( $list, $has_start ) );
		}
		$upcoming = isset( $lists['upcoming'] ) ? count( array_filter( $lists['upcoming'], $has_start ) ) : 0;
		if ( 0 === $events ) {
			return isset( $lists['upcoming'] )
				? array(
					'ok'   => true,
					'note' => 'Squarespace events page, but there are no events on it yet.',
				)
				: array(
					'ok'   => false,
					'note' => "Squarespace page, but it's a blog/page, not an events collection.",
				);
		}
		$past = $events - $upcoming;
		if ( $upcoming > 0 ) {
			$note = sprintf( 'Squarespace events page with %d upcoming event%s.', $upcoming, 1 === $upcoming ? '' : 's' );
		} else {
			$note = 'Squarespace events page. No upcoming events right now' . ( $past > 0 ? " ($past past)" : '' ) . '; new ones will appear automatically.';
		}
		return array(
			'ok'   => true,
			'note' => $note,
		);
	}

	/**
	 * The URL actually fetched to read a candidate.
	 *
	 * @param array $c Candidate.
	 * @return string
	 */
	public static function probe_url( $c ) {
		if ( 'squarespace' === $c['kind'] ) {
			return $c['value'] . ( false !== strpos( $c['value'], '?' ) ? '&' : '?' ) . 'format=json';
		}
		if ( 'ics' === $c['kind'] && ! preg_match( '#^https?://#i', $c['value'] ) ) {
			return 'https://calendar.google.com/calendar/ical/' . rawurlencode( $c['value'] ) . '/public/basic.ics';
		}
		return $c['value'];
	}

	/**
	 * Ready-to-paste feed line: "value | Name | pageUrl".
	 *
	 * @param array $c Candidate.
	 * @return string
	 */
	public static function format_line( $c ) {
		$name  = self::clean_name( $c['name'] );
		$parts = array( $c['value'], '' !== $name ? $name : ( 'ics' === $c['kind'] ? 'Calendar' : 'Events' ) );
		if ( ! empty( $c['pageUrl'] ) && $c['pageUrl'] !== $c['value'] ) {
			$parts[] = $c['pageUrl'];
		}
		return implode( ' | ', $parts );
	}

	/**
	 * Accept "example.org/events" and "webcal://…" as well as full URLs.
	 *
	 * @param string $raw What the admin typed.
	 * @return string
	 */
	public static function normalize_input_url( $raw ) {
		$r = trim( (string) $raw );
		if ( '' === $r ) {
			return '';
		}
		if ( preg_match( '#^webcals?://#i', $r ) ) {
			$r = preg_replace( '/^webcals?:/i', 'https:', $r );
		}
		if ( ! preg_match( '#^[a-z][a-z0-9+.-]*://#i', $r ) ) {
			$r = 'https://' . $r;
		}
		return $r;
	}

	/**
	 * Did the site refuse us (e.g. a Cloudflare challenge)?
	 *
	 * @param array $res Fetch result.
	 * @return bool
	 */
	public static function looks_blocked( $res ) {
		if ( ! empty( $res['blocked'] ) ) {
			return true;
		}
		return ! empty( $res['ok'] ) && preg_match( '/<title>\s*just a moment/i', substr( $res['text'], 0, 2000 ) );
	}

	/* ── Fetching ────────────────────────────────────────────────────── */

	/**
	 * GET a URL. Uses the "safe" HTTP API, which refuses localhost, private
	 * and reserved addresses and unusual ports, so an admin can't aim this at
	 * the server's own network. Deliberately not cached: the admin wants to
	 * see what the site says right now.
	 *
	 * @param string $url     URL.
	 * @param array  $headers Request headers.
	 * @return array{ok:bool,status:int,text:string,blocked:bool}
	 * @throws Exception When the request can't be made at all.
	 */
	public static function fetch( $url, $headers = array() ) {
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 10,
				'redirection'         => 5,
				'limit_response_size' => WPCC_ICS::MAX_FEED_BYTES,
				'user-agent'          => 'CalendarCats/' . WPCC_VERSION . '; ' . home_url( '/' ),
				'headers'             => $headers,
			)
		);
		if ( is_wp_error( $response ) ) {
			throw new Exception( esc_html( $response->get_error_message() ) );
		}
		$status  = (int) wp_remote_retrieve_response_code( $response );
		$server  = strtolower( (string) wp_remote_retrieve_header( $response, 'server' ) );
		$blocked = '' !== (string) wp_remote_retrieve_header( $response, 'cf-mitigated' )
			|| ( in_array( $status, array( 403, 429, 503 ), true ) && false !== strpos( $server, 'cloudflare' ) );
		return array(
			'ok'      => $status >= 200 && $status < 300,
			'status'  => $status,
			'text'    => (string) wp_remote_retrieve_body( $response ),
			'blocked' => $blocked,
		);
	}

	/* ── Orchestration ───────────────────────────────────────────────── */

	/**
	 * Fetch and check one candidate.
	 *
	 * @param array    $c       Candidate.
	 * @param callable $fetcher fn( $url, $headers ): array.
	 * @return array{found:?array,blocked:bool}
	 */
	protected static function verify( $c, $fetcher ) {
		$speculative = ! empty( $c['speculative'] );
		$make        = function ( $verified, $note ) use ( $c ) {
			return array_merge(
				$c,
				array(
					'verified' => $verified,
					'note'     => $note,
					'line'     => self::format_line( $c ),
				)
			);
		};
		try {
			$res = call_user_func(
				$fetcher,
				self::probe_url( $c ),
				array( 'Accept' => 'squarespace' === $c['kind'] ? 'application/json' : '*/*' )
			);
			if ( self::looks_blocked( $res ) ) {
				return array(
					'found'   => $speculative ? null : $make( false, "This site blocks automated requests, so the calendar can't read it from the server." ),
					'blocked' => true,
				);
			}
			if ( ! $res['ok'] ) {
				if ( $speculative ) {
					return array(
						'found'   => null,
						'blocked' => false,
					);
				}
				$note = ( 404 === $res['status'] && 'ics' === $c['kind'] && ! preg_match( '#^https?://#i', $c['value'] ) )
					? "This Google Calendar isn't public (404). Ask the owner to make it public, then try again."
					: 'The link returned HTTP ' . $res['status'] . '.';
				return array(
					'found'   => $make( false, $note ),
					'blocked' => false,
				);
			}
			if ( 'ics' === $c['kind'] ) {
				$check = self::check_ics( $res['text'] );
			} elseif ( 'rss' === $c['kind'] ) {
				$check = self::check_rss( $res['text'] );
			} else {
				$check = self::check_squarespace( $res['text'] );
			}
			if ( ! $check['ok'] && $speculative ) {
				return array(
					'found'   => null,
					'blocked' => false,
				);
			}
			// A calendar's own name is a better label than the site's when the page carries several.
			if ( ! empty( $check['name'] ) && 'ics' === $c['kind'] ) {
				$c['name'] = $check['name'];
			}
			return array(
				'found'   => array_merge(
					$c,
					array(
						'verified' => $check['ok'],
						'note'     => $check['note'],
						'line'     => self::format_line( $c ),
					)
				),
				'blocked' => false,
			);
		} catch ( Exception $e ) {
			if ( $speculative ) {
				return array(
					'found'   => null,
					'blocked' => false,
				);
			}
			return array(
				'found'   => $make( false, "Couldn't be fetched: " . $e->getMessage() ),
				'blocked' => false,
			);
		}
	}

	/**
	 * Is the body itself a feed (the admin pasted a feed URL, not a page)?
	 *
	 * @param array  $res      Fetch result.
	 * @param string $page_url The URL fetched.
	 * @return array|null Candidate.
	 */
	protected static function classify_body( $res, $page_url ) {
		$head = substr( ltrim( $res['text'] ), 0, 4000 );
		if ( preg_match( '/^BEGIN:VCALENDAR/i', $head ) ) {
			return array(
				'kind'    => 'ics',
				'value'   => $page_url,
				'name'    => '',
				'pageUrl' => '',
			);
		}
		if ( preg_match( '/^\s*[{[]/', $head ) && preg_match( '/"upcoming"|"items"/', substr( $res['text'], 0, 20000 ) ) ) {
			return array(
				'kind'    => 'squarespace',
				'value'   => self::strip_query( $page_url ),
				'name'    => '',
				'pageUrl' => '',
			);
		}
		if ( preg_match( '/^(<\?xml[^>]*>\s*)?<(rss|feed|rdf:RDF)\b/i', $head ) ) {
			return array(
				'kind'    => 'rss',
				'value'   => $page_url,
				'name'    => '',
				'pageUrl' => '',
			);
		}
		return null;
	}

	/**
	 * Find and check calendar sources on a page.
	 *
	 * @param string        $input   Whatever the admin typed.
	 * @param callable|null $fetcher fn( $url, $headers ): array. Defaults to self::fetch().
	 * @return array{pageUrl:string,siteName:string,found:array,blocked:bool,message:string}
	 * @throws Exception When the page itself can't be fetched at all.
	 */
	public static function discover( $input, $fetcher = null ) {
		if ( null === $fetcher ) {
			$fetcher = array( __CLASS__, 'fetch' );
		}
		$page_url = self::normalize_input_url( $input );
		$empty    = function ( $message, $blocked = false ) use ( $page_url ) {
			return array(
				'pageUrl'  => $page_url,
				'siteName' => '',
				'found'    => array(),
				'blocked'  => $blocked,
				'message'  => $message,
			);
		};
		if ( '' === $page_url || null === self::split_url( $page_url ) ) {
			return $empty( 'Enter the address of a web page.' );
		}

		$started = microtime( true );
		$ua_html = array( 'Accept' => 'text/html,application/xhtml+xml,*/*' );
		$res     = call_user_func( $fetcher, $page_url, $ua_html );
		if ( self::looks_blocked( $res ) ) {
			return $empty(
				"This site blocks automated requests (it asks visitors to prove they're human), so the calendar can't read it. " .
				'If you can find a calendar subscribe / iCal link in your own browser, paste that link here instead.',
				true
			);
		}
		if ( ! $res['ok'] ) {
			return $empty( 'The page returned HTTP ' . $res['status'] . ', so nothing could be read from it.' );
		}

		// The admin pasted a feed directly.
		$direct = self::classify_body( $res, $page_url );
		if ( null !== $direct ) {
			$one = self::verify(
				$direct,
				function () use ( $res ) {
					return $res;
				}
			);
			if ( null !== $one['found'] ) {
				$f = $one['found'];
				if ( '' === $f['name'] ) {
					$parts     = self::split_url( $page_url );
					$f['name'] = null === $parts ? 'Events' : self::clean_name( preg_replace( '/^www\./i', '', $parts['host'] ) );
					$f['line'] = self::format_line( $f );
				}
				return array(
					'pageUrl'  => $page_url,
					'siteName' => $f['name'],
					'found'    => array( self::public_source( $f ) ),
					'blocked'  => false,
					'message'  => 'That link is a calendar feed itself.',
				);
			}
		}

		$ex     = self::extract_candidates( $res['text'], $page_url );
		$parts  = self::split_url( $page_url );
		$origin = $parts['scheme'] . '://' . $parts['host'];

		$probes = $ex['candidates'];
		$have   = function ( $kind, $v ) use ( &$probes ) {
			foreach ( $probes as $p ) {
				if ( $p['kind'] === $kind && strtolower( $p['value'] ) === strtolower( $v ) ) {
					return true;
				}
			}
			return false;
		};
		$has_kind = function ( $kind ) use ( &$probes ) {
			foreach ( $probes as $p ) {
				if ( $p['kind'] === $kind ) {
					return true;
				}
			}
			return false;
		};

		if ( $ex['hints']['squarespace'] ) {
			$links = array_slice( array_merge( array( self::strip_query( $page_url ) ), $ex['eventLinks'] ), 0, 5 );
			foreach ( $links as $link ) {
				if ( ! $have( 'squarespace', $link ) ) {
					$probes[] = array(
						'kind'        => 'squarespace',
						'value'       => $link,
						'name'        => $ex['siteName'],
						'pageUrl'     => '',
						'speculative' => true,
					);
				}
			}
		}
		if ( $ex['hints']['tribe'] && ! $has_kind( 'ics' ) ) {
			foreach ( array( $origin . '/events/?ical=1', self::strip_query( $page_url ) . '?ical=1' ) as $v ) {
				if ( ! $have( 'ics', $v ) ) {
					$probes[] = array(
						'kind'        => 'ics',
						'value'       => $v,
						'name'        => $ex['siteName'],
						'pageUrl'     => $page_url,
						'speculative' => true,
					);
				}
			}
		}
		if ( $ex['hints']['wildApricot'] && ! $has_kind( 'rss' ) ) {
			$v = $origin . '/events/rss';
			if ( ! $have( 'rss', $v ) ) {
				$probes[] = array(
					'kind'        => 'rss',
					'value'       => $v,
					'name'        => $ex['siteName'],
					'pageUrl'     => $page_url,
					'speculative' => true,
				);
			}
		}

		$found   = array();
		$blocked = false;
		$skipped = 0;
		foreach ( array_slice( $probes, 0, self::MAX_PROBES ) as $c ) {
			// Requests here run one after another, so cap the total time.
			if ( ( microtime( true ) - $started ) > self::TIME_BUDGET ) {
				++$skipped;
				continue;
			}
			$r = self::verify( $c, $fetcher );
			if ( $r['blocked'] ) {
				$blocked = true;
			}
			if ( null !== $r['found'] ) {
				$found[] = self::public_source( $r['found'] );
			}
		}

		// Squarespace probes can resolve to the same collection through different links.
		$uniq = array();
		foreach ( $found as $f ) {
			$k = $f['kind'] . ':' . rtrim( strtolower( $f['value'] ), '/' );
			if ( ! isset( $uniq[ $k ] ) || ( $f['verified'] && ! $uniq[ $k ]['verified'] ) ) {
				$uniq[ $k ] = $f;
			}
		}
		$list = array_values( $uniq );
		$rank = array(
			'ics'         => 0,
			'squarespace' => 1,
			'rss'         => 2,
		);
		foreach ( $list as $i => $f ) {
			$list[ $i ]['_i'] = $i;
		}
		usort(
			$list,
			function ( $a, $b ) use ( $rank ) {
				if ( $a['verified'] !== $b['verified'] ) {
					return $a['verified'] ? -1 : 1;
				}
				if ( $rank[ $a['kind'] ] !== $rank[ $b['kind'] ] ) {
					return $rank[ $a['kind'] ] - $rank[ $b['kind'] ];
				}
				return $a['_i'] - $b['_i'];
			}
		);
		foreach ( $list as $i => $f ) {
			unset( $list[ $i ]['_i'] );
		}

		$message = '';
		if ( ! $list ) {
			$message = $blocked
				? 'This site blocks automated requests, so nothing could be checked.'
				: "No calendar feed was found on this page. That's common \xE2\x80\x94 many sites show events without publishing a feed. " .
					'Try the site\'s own events page, or look for a "Subscribe", "iCal" or "Add to Google Calendar" link and paste that.';
		} else {
			$any = false;
			foreach ( $list as $f ) {
				$any = $any || $f['verified'];
			}
			if ( ! $any ) {
				$message = 'Found some links, but none of them look usable. See the notes below.';
			}
		}
		if ( $skipped > 0 ) {
			$message = trim( $message . ' The site was slow to respond, so some links were not checked.' );
		}
		return array(
			'pageUrl'  => $page_url,
			'siteName' => $ex['siteName'],
			'found'    => $list,
			'blocked'  => $blocked,
			'message'  => $message,
		);
	}

	/**
	 * The fields the admin screen needs.
	 *
	 * @param array $f Verified candidate.
	 * @return array
	 */
	protected static function public_source( $f ) {
		return array(
			'kind'     => $f['kind'],
			'value'    => $f['value'],
			'name'     => $f['name'],
			'pageUrl'  => $f['pageUrl'],
			'verified' => (bool) $f['verified'],
			'note'     => $f['note'],
			'line'     => $f['line'],
		);
	}
}
