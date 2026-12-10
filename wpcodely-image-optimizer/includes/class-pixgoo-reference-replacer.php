<?php
/**
 * Reference Replacer: finds and replaces references to a duplicate attachment
 * (URLs, relative paths, wp-image-ID classes, block ids, galleries, builder data).
 *
 * One text engine (transform_text) is used for BOTH detection and replacement so
 * that what is reported is exactly what is changed.
 *
 * @package WPCodely
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PixGoo_Reference_Replacer {

	/** Keys whose numeric value is always an attachment ID (or ID list). */
	const ID_KEYS = array(
		'attachment_id', 'attachment_ids', 'image_id', 'image_ids', 'media_id', 'thumbnail_id',
		'custom_logo', 'site_icon', 'site_logo', 'logo_id', 'ids', 'gallery_ids', 'background_image_id',
	);

	/** Keys that are treated as an ID only when a sibling value refers to the duplicate file. */
	const SIBLING_ID_KEYS = array( 'id', 'ID' );

	/** Block names (without "core/") and the attribute keys that carry attachment IDs. */
	const BLOCK_KEYS = array(
		'image'      => array( 'id' ),
		'gallery'    => array( 'ids' ),
		'cover'      => array( 'id' ),
		'media-text' => array( 'mediaId' ),
		'file'       => array( 'id' ),
		'video'      => array( 'id' ),
		'audio'      => array( 'id' ),
		'site-logo'  => array( 'id' ),
	);

	/* ---------------------------------------------------------------------
	 * Context
	 * ------------------------------------------------------------------ */

	/**
	 * Build the replacement context for a duplicate/original pair.
	 * $original_id may be 0 when only detection is needed.
	 */
	public static function build_context( $duplicate_id, $original_id = 0 ) {
		$duplicate_id = (int) $duplicate_id;
		$original_id  = (int) $original_id;

		$ctx = array(
			'valid'     => false,
			'dup_id'    => $duplicate_id,
			'orig_id'   => $original_id,
			'dup_stems' => array(),
			'dup_ext'   => '',
			'dup_dir'   => '',
			'base_path' => '',
			'hosts'     => array(),
			'orig'      => null,
		);

		$dup_url  = $duplicate_id ? wp_get_attachment_url( $duplicate_id ) : false;
		$dup_file = $duplicate_id ? (string) get_post_meta( $duplicate_id, '_wp_attached_file', true ) : '';
		if ( ! $dup_url || '' === $dup_file ) {
			return $ctx;
		}

		$dup_file = ltrim( str_replace( '\\', '/', $dup_file ), '/' );
		$dir      = dirname( $dup_file );
		$dir      = ( '.' === $dir ) ? '' : $dir;
		$ext      = pathinfo( $dup_file, PATHINFO_EXTENSION );
		if ( '' === $ext ) {
			return $ctx;
		}

		$stems   = array();
		$stems[] = pathinfo( $dup_file, PATHINFO_FILENAME );

		// An unscaled original (big.jpg) may still be referenced when WP made big-scaled.jpg.
		$meta = wp_get_attachment_metadata( $duplicate_id );
		if ( is_array( $meta ) && ! empty( $meta['original_image'] ) && is_string( $meta['original_image'] ) ) {
			$ostem = pathinfo( $meta['original_image'], PATHINFO_FILENAME );
			if ( '' !== $ostem && ! in_array( $ostem, $stems, true ) ) {
				$stems[] = $ostem;
			}
		}

		// Uploads base path (e.g. /wp-content/uploads) = URL path minus the relative file.
		$url_path  = (string) wp_parse_url( $dup_url, PHP_URL_PATH );
		$base_path = '';
		$pos       = strrpos( $url_path, '/' . $dup_file );
		if ( false !== $pos ) {
			$base_path = substr( $url_path, 0, $pos );
		} else {
			$base_path = rtrim( dirname( $url_path ), '/' );
			if ( '' !== $dir && substr( $base_path, -strlen( $dir ) ) === $dir ) {
				$base_path = rtrim( substr( $base_path, 0, -strlen( $dir ) ), '/' );
			}
		}

		$hosts = array();
		$h     = wp_parse_url( $dup_url, PHP_URL_HOST );
		if ( $h ) {
			$hosts[] = strtolower( $h );
		}

		$ctx['valid']     = true;
		$ctx['dup_stems'] = $stems;
		$ctx['dup_ext']   = $ext;
		$ctx['dup_dir']   = $dir;
		$ctx['base_path'] = trim( $base_path, '/' );

		if ( $original_id ) {
			$orig_url  = wp_get_attachment_url( $original_id );
			$orig_file = (string) get_post_meta( $original_id, '_wp_attached_file', true );
			if ( ! $orig_url || '' === $orig_file ) {
				$ctx['valid'] = false;
				return $ctx;
			}
			$orig_file = ltrim( str_replace( '\\', '/', $orig_file ), '/' );
			$odir      = dirname( $orig_file );
			$odir      = ( '.' === $odir ) ? '' : $odir;
			$omd       = wp_get_attachment_metadata( $original_id );
			$sizes     = array();
			if ( is_array( $omd ) && ! empty( $omd['sizes'] ) && is_array( $omd['sizes'] ) ) {
				foreach ( $omd['sizes'] as $s ) {
					if ( is_array( $s ) && ! empty( $s['file'] ) && ! empty( $s['width'] ) && ! empty( $s['height'] ) ) {
						$sizes[] = array(
							'file'   => (string) $s['file'],
							'width'  => (int) $s['width'],
							'height' => (int) $s['height'],
						);
					}
				}
			}
			$ctx['orig'] = array(
				'url'      => $orig_url,
				'file'     => basename( $orig_file ),
				'dir'      => $odir,
				'sizes'    => $sizes,
				'width'    => is_array( $omd ) && ! empty( $omd['width'] ) ? (int) $omd['width'] : 0,
				'height'   => is_array( $omd ) && ! empty( $omd['height'] ) ? (int) $omd['height'] : 0,
				'scheme'   => (string) wp_parse_url( $orig_url, PHP_URL_SCHEME ),
				'host'     => (string) wp_parse_url( $orig_url, PHP_URL_HOST ),
				'url_path' => trim( dirname( (string) wp_parse_url( $orig_url, PHP_URL_PATH ) ), '/' ),
			);
			$oh          = wp_parse_url( $orig_url, PHP_URL_HOST );
			if ( $oh ) {
				$hosts[] = strtolower( $oh );
			}
		}

		// Same-site hosts (only when WordPress functions exist).
		foreach ( array( 'home_url', 'site_url' ) as $fn ) {
			if ( function_exists( $fn ) ) {
				$sh = wp_parse_url( call_user_func( $fn ), PHP_URL_HOST );
				if ( $sh ) {
					$hosts[] = strtolower( $sh );
				}
			}
		}
		if ( function_exists( 'wp_upload_dir' ) ) {
			$up = wp_upload_dir( null, false );
			if ( is_array( $up ) && ! empty( $up['baseurl'] ) ) {
				$uh = wp_parse_url( $up['baseurl'], PHP_URL_HOST );
				if ( $uh ) {
					$hosts[] = strtolower( $uh );
				}
			}
		}
		$ctx['hosts'] = array_values( array_unique( $hosts ) );

		return $ctx;
	}

	/* ---------------------------------------------------------------------
	 * Text engine
	 * ------------------------------------------------------------------ */

	/**
	 * Detect and (optionally) replace references inside a text blob.
	 *
	 * @return array [ string $new_text, bool $found ]
	 */
	public static function transform_text( $text, $ctx, $do_replace = true, $detect = true ) {
		if ( ! is_string( $text ) || '' === $text || empty( $ctx['valid'] ) ) {
			return array( $text, false );
		}

		$found   = false;
		$can_rep = $do_replace && ! empty( $ctx['orig'] );
		$dup_id  = (int) $ctx['dup_id'];
		$orig_id = (int) $ctx['orig_id'];

		// Quick reject: none of the needles present.
		$needles = array( 'wp-image-' . $dup_id, 'attachment_' . $dup_id, (string) $dup_id );
		foreach ( $ctx['dup_stems'] as $st ) {
			$needles[] = $st;
		}
		$hit = false;
		foreach ( $needles as $n ) {
			if ( false !== strpos( $text, $n ) ) {
				$hit = true;
				break;
			}
		}
		if ( ! $hit ) {
			return array( $text, false );
		}

		$stem_alt = implode( '|', array_map( static function ( $s ) {
			return preg_quote( $s, '#' );
		}, $ctx['dup_stems'] ) );
		$ext_re   = preg_quote( $ctx['dup_ext'], '#' );
		$sl       = '(?:\\\\)?/'; // slash, optionally JSON-escaped.
		$suffix   = '((?:-scaled)?(?:-e\d+)?)(?:-(\d+)x(\d+))?';

		$path_re = function ( $dir ) use ( $sl, $stem_alt, $suffix, $ext_re ) {
			$d = '';
			if ( '' !== $dir ) {
				$d = str_replace( '/', $sl, preg_quote( $dir, '#' ) ) . $sl;
			}
			return $d . '(' . $stem_alt . ')' . $suffix . '\.' . $ext_re . '(?![A-Za-z0-9_])';
		};

		// A) Absolute / protocol-relative URLs.
		$base_re = '' === $ctx['base_path'] ? '' : str_replace( '/', $sl, preg_quote( $ctx['base_path'], '#' ) ) . $sl;
		$re_abs  = '#(?<![A-Za-z0-9_])((?:https?:)?(?:\\\\)?/(?:\\\\)?/)([^/\\\\\s"\'<>()\[\]{}]+)' . $sl . $base_re . $path_re( $ctx['dup_dir'] ) . '#';
		$text    = preg_replace_callback(
			$re_abs,
			function ( $m ) use ( &$found, $can_rep, $ctx ) {
				$m     = array_pad( $m, 7, '' );
				$host  = strtolower( preg_replace( '#:\d+$#', '', $m[2] ) );
				$found = true; // Detected (other hosts are reported but never rewritten).
				if ( ! $can_rep || ! in_array( $host, $ctx['hosts'], true ) ) {
					return $m[0];
				}
				$file    = self::pick_target_file( $m[3], $m[4], $m[5], $m[6], $ctx );
				$o       = $ctx['orig'];
				$escaped = ( false !== strpos( $m[0], '\\/' ) );
				$path    = $o['host'] . '/' . ltrim( preg_replace( '#/{2,}#', '/', $o['url_path'] . '/' . $file ), '/' );
				if ( 0 === strpos( $m[1], '//' ) || 0 === strpos( $m[1], '\\/' ) ) {
					$prefix = $escaped ? '\\/\\/' : '//'; // Protocol-relative stays protocol-relative.
				} else {
					$prefix = ( $o['scheme'] ? $o['scheme'] : 'https' ) . ':' . ( $escaped ? '\\/\\/' : '//' );
				}
				$out = $prefix . $path;
				return $escaped ? $prefix . str_replace( '/', '\\/', $path ) : $out;
			},
			$text
		);

		// B) Root-relative / uploads-relative paths (no host).
		if ( '' !== $ctx['base_path'] ) {
			$re_root = '#(?<![A-Za-z0-9_.\-:/\\\\])((?:\\\\)?/)?' . $base_re . $path_re( $ctx['dup_dir'] ) . '#';
			$text    = preg_replace_callback(
				$re_root,
				function ( $m ) use ( &$found, $can_rep, $ctx ) {
					$m     = array_pad( $m, 6, '' );
					$found = true;
					if ( ! $can_rep ) {
						return $m[0];
					}
					$file = self::pick_target_file( $m[2], $m[3], $m[4], $m[5], $ctx );
					$o    = $ctx['orig'];
					$esc  = ( false !== strpos( $m[0], '\\/' ) );
					$out  = trim( $o['url_path'] . '/' . $file, '/' );
					if ( '' !== $m[1] ) {
						$out = '/' . $out; // Keep a leading slash if the source had one.
					}
					return $esc ? str_replace( '/', '\\/', $out ) : $out;
				},
				$text
			);
		}

		// C) Bare upload-relative paths (2024/05/photo.jpg).
		$rel_dir = $ctx['dup_dir'];
		$re_rel  = '#(?<![A-Za-z0-9_.\-/\\\\])' . $path_re( $rel_dir ) . '#';
		$text    = preg_replace_callback(
			$re_rel,
			function ( $m ) use ( &$found, $can_rep, $ctx ) {
				$m     = array_pad( $m, 5, '' );
				$found = true;
				if ( ! $can_rep ) {
					return $m[0];
				}
				$file = self::pick_target_file( $m[1], $m[2], $m[3], $m[4], $ctx );
				$o    = $ctx['orig'];
				$esc  = ( false !== strpos( $m[0], '\\/' ) );
				$out  = ( '' !== $o['dir'] ? $o['dir'] . '/' : '' ) . $file;
				return $esc ? str_replace( '/', '\\/', $out ) : $out;
			},
			$text
		);

		// D) wp-image-ID class.
		$text = preg_replace_callback(
			'#(?<![A-Za-z0-9_\-])wp-image-' . $dup_id . '(?![0-9])#',
			function ( $m ) use ( &$found, $can_rep, $orig_id ) {
				$found = true;
				return ( $can_rep && $orig_id ) ? 'wp-image-' . $orig_id : $m[0];
			},
			$text
		);

		// E) Gutenberg block comments (only known attachment blocks and keys).
		if ( false !== strpos( $text, '<!--' ) ) {
			$text = preg_replace_callback(
				'#<!--\s+wp:([a-z][a-z0-9_-]*(?:/[a-z][a-z0-9_-]*)?)\s+(\{.*?\})(\s+/?-->)#s',
				function ( $m ) use ( &$found, $can_rep, $dup_id, $orig_id ) {
					$name = preg_replace( '#^core/#', '', $m[1] );
					if ( ! isset( self::BLOCK_KEYS[ $name ] ) ) {
						return $m[0];
					}
					$json = $m[2];
					foreach ( self::BLOCK_KEYS[ $name ] as $key ) {
						if ( 'ids' === $key ) {
							$json = preg_replace_callback(
								'#("ids"\s*:\s*\[)([^\]]*)(\])#',
								function ( $g ) use ( &$found, $can_rep, $dup_id, $orig_id ) {
									if ( ! self::id_list_contains( $g[2], $dup_id ) ) {
										return $g[0];
									}
									$found = true;
									return ( $can_rep && $orig_id ) ? $g[1] . self::replace_in_id_list( $g[2], $dup_id, $orig_id ) . $g[3] : $g[0];
								},
								$json
							);
						} else {
							$json = preg_replace_callback(
								'#("' . preg_quote( $key, '#' ) . '"\s*:\s*"?)' . $dup_id . '("?)(?![0-9.])#',
								function ( $g ) use ( &$found, $can_rep, $orig_id, $dup_id ) {
									$found = true;
									return ( $can_rep && $orig_id ) ? $g[1] . $orig_id . $g[2] : $g[0];
								},
								$json
							);
						}
					}
					return '<!-- wp:' . $m[1] . ' ' . $json . $m[3];
				},
				$text
			);
		}

		// F) Shortcodes: [gallery ids="..."], [playlist ids="..."], [caption id="attachment_N"].
		if ( false !== strpos( $text, '[' ) ) {
			$text = preg_replace_callback(
				'#\[(?:gallery|playlist)\b[^\]]*\]#',
				function ( $m ) use ( &$found, $can_rep, $dup_id, $orig_id ) {
					return preg_replace_callback(
						'#(\bids\s*=\s*["\'])([^"\']*)(["\'])#',
						function ( $g ) use ( &$found, $can_rep, $dup_id, $orig_id ) {
							if ( ! self::id_list_contains( $g[2], $dup_id ) ) {
								return $g[0];
							}
							$found = true;
							return ( $can_rep && $orig_id ) ? $g[1] . self::replace_in_id_list( $g[2], $dup_id, $orig_id ) . $g[3] : $g[0];
						},
						$m[0]
					);
				},
				$text
			);
			$text = preg_replace_callback(
				'#(\[caption\b[^\]]*?\bid\s*=\s*["\']attachment_)' . $dup_id . '(?![0-9])#',
				function ( $m ) use ( &$found, $can_rep, $orig_id ) {
					$found = true;
					return ( $can_rep && $orig_id ) ? $m[1] . $orig_id : $m[0];
				},
				$text
			);
		}

		return array( $text, $found );
	}

	/**
	 * Choose the file name (in the original's folder) that replaces a given duplicate variant.
	 */
	protected static function pick_target_file( $stem, $flags, $w, $h, $ctx ) {
		$o    = $ctx['orig'];
		$full = $o['file'];
		if ( '' === (string) $w || '' === (string) $h ) {
			return $full; // Full size, -scaled, -eNNN.
		}
		$w = (int) $w;
		$h = (int) $h;
		foreach ( $o['sizes'] as $s ) {
			if ( $s['width'] === $w && $s['height'] === $h ) {
				return $s['file'];
			}
		}
		// Smallest bigger size with (about) the same aspect ratio; otherwise the full file.
		if ( $h > 0 ) {
			$ratio = $w / $h;
			$best  = null;
			foreach ( $o['sizes'] as $s ) {
				if ( $s['width'] >= $w && $s['height'] >= $h && $s['height'] > 0 ) {
					$r = $s['width'] / $s['height'];
					if ( abs( $r - $ratio ) / $ratio <= 0.02 && ( null === $best || $s['width'] < $best['width'] ) ) {
						$best = $s;
					}
				}
			}
			if ( $best ) {
				return $best['file'];
			}
		}
		return $full;
	}

	/* ---------------------------------------------------------------------
	 * ID list helpers ("3, 12 ,9")
	 * ------------------------------------------------------------------ */

	public static function id_list_contains( $list, $id ) {
		foreach ( explode( ',', (string) $list ) as $tok ) {
			if ( trim( $tok ) === (string) (int) $id ) {
				return true;
			}
		}
		return false;
	}

	public static function replace_in_id_list( $list, $dup_id, $orig_id ) {
		$tokens   = explode( ',', (string) $list );
		$has_orig = false;
		foreach ( $tokens as $tok ) {
			if ( trim( $tok ) === (string) (int) $orig_id ) {
				$has_orig = true;
				break;
			}
		}
		$out = array();
		foreach ( $tokens as $tok ) {
			if ( trim( $tok ) === (string) (int) $dup_id ) {
				if ( $has_orig ) {
					continue; // Original already in the list: drop the duplicate entry.
				}
				$has_orig = true;
				$tok      = str_replace( (string) (int) $dup_id, (string) (int) $orig_id, $tok );
			}
			$out[] = $tok;
		}
		return implode( ',', $out );
	}

	/* ---------------------------------------------------------------------
	 * Structure walker (serialized, JSON, arrays, objects)
	 * ------------------------------------------------------------------ */

	/**
	 * @param mixed $value    Raw string (plain / JSON / serialized) or already decoded array/object.
	 * @param bool  $scalar_hint Treat a bare numeric equal to the duplicate ID as an ambiguous reference.
	 * @return array value, changed, found, ambiguous, unsafe
	 */
	public static function process_value( $value, $ctx, $do_replace = true, $detect = true, $scalar_hint = false ) {
		$state   = array(
			'changed'   => false,
			'found'     => false,
			'ambiguous' => false,
			'unsafe'    => false,
		);
		$can_rep = $do_replace && ! empty( $ctx['orig'] );

		$new = self::walk_any( $value, $ctx, $can_rep, $state, $scalar_hint, '', 0 );

		return array(
			'value'     => $new,
			'changed'   => $state['changed'],
			'found'     => $state['found'],
			'ambiguous' => $state['ambiguous'],
			'unsafe'    => $state['unsafe'],
		);
	}

	protected static function walk_any( $value, $ctx, $can_rep, &$state, $hint, $key, $depth ) {
		if ( $depth > 40 ) {
			return $value;
		}

		if ( is_string( $value ) ) {
			$trim = trim( $value );

			// Serialized string.
			if ( '' !== $trim && is_serialized( $trim ) ) {
				$data = @unserialize( $trim, array( 'allowed_classes' => array( 'stdClass' ) ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Reads stored values of other plugins; no classes except stdClass are created.
				if ( false === $data && 'b:0;' !== $trim ) {
					$state['unsafe'] = true;
					$t               = self::transform_text( $value, $ctx, false, true );
					$state['found']  = $state['found'] || $t[1];
					return $value;
				}
				if ( self::has_incomplete_class( $data, 0 ) ) {
					$state['unsafe'] = true;
					$t               = self::transform_text( $value, $ctx, false, true );
					$state['found']  = $state['found'] || $t[1];
					return $value;
				}
				$sub                = $state;
				$sub['changed']     = false;
				$new                = self::walk_any( $data, $ctx, $can_rep, $sub, $hint, $key, $depth + 1 );
				$state['found']     = $state['found'] || $sub['found'];
				$state['ambiguous'] = $state['ambiguous'] || $sub['ambiguous'];
				$state['unsafe']    = $state['unsafe'] || $sub['unsafe'];
				if ( $sub['changed'] ) {
					$state['changed'] = true;
					return serialize( $new ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Writes the value back in the same format it was stored in.
				}
				return $value;
			}

			// JSON string.
			if ( '' !== $trim && ( '{' === $trim[0] || '[' === $trim[0] ) ) {
				$decoded = json_decode( $trim, false, 512 );
				if ( JSON_ERROR_NONE === json_last_error() && ( is_array( $decoded ) || is_object( $decoded ) ) ) {
					$sub                = $state;
					$sub['changed']     = false;
					$new                = self::walk_any( $decoded, $ctx, $can_rep, $sub, $hint, $key, $depth + 1 );
					$state['found']     = $state['found'] || $sub['found'];
					$state['ambiguous'] = $state['ambiguous'] || $sub['ambiguous'];
					$state['unsafe']    = $state['unsafe'] || $sub['unsafe'];
					if ( $sub['changed'] ) {
						$state['changed'] = true;
						$flags            = 0;
						if ( false === strpos( $trim, '\\/' ) ) {
							$flags |= JSON_UNESCAPED_SLASHES;
						}
						if ( ! preg_match( '/\\\\u[0-9a-f]{4}/i', $trim ) ) {
							$flags |= JSON_UNESCAPED_UNICODE;
						}
						$enc = wp_json_encode( $new, $flags );
						return ( false === $enc ) ? $value : $enc;
					}
					return $value;
				}
			}

			// Bare numeric equal to the duplicate ID.
			if ( '' !== $trim && ctype_digit( $trim ) && (int) $trim === (int) $ctx['dup_id'] ) {
				if ( '' !== $key && self::is_id_key( $key ) ) {
					$state['found'] = true;
					if ( $can_rep ) {
						$state['changed'] = true;
						return (string) (int) $ctx['orig_id'];
					}
					return $value;
				}
				if ( $hint ) {
					$state['ambiguous'] = true;
				}
				return $value;
			}

			// Comma separated ID list under an ID key.
			if ( '' !== $key && self::is_id_key( $key ) && false !== strpos( $trim, ',' ) && preg_match( '/^[0-9,\s]+$/', $trim ) && self::id_list_contains( $trim, $ctx['dup_id'] ) ) {
				$state['found'] = true;
				if ( $can_rep ) {
					$state['changed'] = true;
					return self::replace_in_id_list( $value, $ctx['dup_id'], $ctx['orig_id'] );
				}
				return $value;
			}

			// Text.
			$t = self::transform_text( $value, $ctx, $can_rep, true );
			if ( $t[1] ) {
				$state['found'] = true;
			}
			if ( $can_rep && $t[0] !== $value ) {
				$state['changed'] = true;
				return $t[0];
			}
			return $value;
		}

		if ( is_int( $value ) ) {
			if ( $value === (int) $ctx['dup_id'] ) {
				if ( '' !== $key && self::is_id_key( $key ) ) {
					$state['found'] = true;
					if ( $can_rep ) {
						$state['changed'] = true;
						return (int) $ctx['orig_id'];
					}
				} elseif ( $hint ) {
					$state['ambiguous'] = true;
				}
			}
			return $value;
		}

		if ( is_array( $value ) || is_object( $value ) ) {
			$is_obj = is_object( $value );
			$arr    = $is_obj ? get_object_vars( $value ) : $value;

			// Does a sibling string value point at the duplicate file?
			$sibling_ref = false;
			foreach ( $arr as $v ) {
				if ( is_string( $v ) && '' !== $v && false === strpos( $v, '{' ) ) {
					$t = self::transform_text( $v, $ctx, false, true );
					if ( $t[1] ) {
						$sibling_ref = true;
						break;
					}
				}
			}

			$is_id_list = '' !== $key && ( self::is_id_key( $key ) );
			$child_hint = $hint || ( '' !== $key && self::is_image_like_key( $key ) );
			$out        = array();
			foreach ( $arr as $k => $v ) {
				$ks = (string) $k;
				if ( $sibling_ref && in_array( $ks, self::SIBLING_ID_KEYS, true ) && ( is_int( $v ) || ( is_string( $v ) && ctype_digit( $v ) ) ) && (int) $v === (int) $ctx['dup_id'] ) {
					$state['found'] = true;
					if ( $can_rep ) {
						$state['changed'] = true;
						$out[ $k ]        = is_int( $v ) ? (int) $ctx['orig_id'] : (string) (int) $ctx['orig_id'];
					} else {
						$out[ $k ] = $v;
					}
					continue;
				}
				$child_key = is_int( $k ) ? ( $is_id_list ? $key : '' ) : $ks;
				$child_h   = ( is_int( $k ) ? $child_hint : ( $child_hint || self::is_image_like_key( $ks ) ) );
				$out[ $k ] = self::walk_any( $v, $ctx, $can_rep, $state, $child_h, $child_key, $depth + 1 );
			}

			// Under an ID list key: avoid duplicates after replacement.
			if ( $is_id_list && $state['changed'] && $can_rep && array_keys( $out ) === range( 0, count( $out ) - 1 ) ) {
				$seen = array();
				$ded  = array();
				foreach ( $out as $v ) {
					$sig = is_scalar( $v ) ? (string) $v : serialize( $v ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Only used to compare two values; never stored.
					if ( isset( $seen[ $sig ] ) ) {
						continue;
					}
					$seen[ $sig ] = true;
					$ded[]        = $v;
				}
				$out = $ded;
			}

			if ( $is_obj ) {
				$o = clone $value;
				foreach ( array_keys( $arr ) as $k ) {
					unset( $o->$k );
				}
				foreach ( $out as $k => $v ) {
					$o->$k = $v;
				}
				return $o;
			}
			return $out;
		}

		return $value;
	}

	protected static function is_id_key( $key ) {
		return in_array( strtolower( (string) $key ), self::ID_KEYS, true );
	}

	protected static function is_image_like_key( $key ) {
		return (bool) preg_match( '/(image|img|photo|picture|thumb|gallery|logo|icon|banner|avatar|background|media|attachment|poster|cover)/i', (string) $key );
	}

	protected static function has_incomplete_class( $data, $depth ) {
		if ( $depth > 40 ) {
			return false;
		}
		if ( $data instanceof __PHP_Incomplete_Class ) {
			return true;
		}
		if ( is_array( $data ) || is_object( $data ) ) {
			foreach ( (array) $data as $v ) {
				if ( self::has_incomplete_class( $v, $depth + 1 ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Process one stored meta/option value given its key (known ID keys are replaced directly).
	 *
	 * @param string $key Meta key / option name.
	 * @param string $raw Raw database value.
	 */
	public static function process_stored_value( $key, $raw, $ctx, $do_replace = true ) {
		$raw_t   = is_string( $raw ) ? trim( $raw ) : '';
		$can_rep = $do_replace && ! empty( $ctx['orig'] );

		// Known scalar ID keys.
		if ( in_array( $key, array( '_thumbnail_id', 'thumbnail_id', 'site_icon', 'site_logo' ), true ) && ctype_digit( $raw_t ) ) {
			if ( (int) $raw_t !== (int) $ctx['dup_id'] ) {
				return array( 'value' => $raw, 'changed' => false, 'found' => false, 'ambiguous' => false, 'unsafe' => false );
			}
			return array(
				'value'     => $can_rep ? (string) (int) $ctx['orig_id'] : $raw,
				'changed'   => $can_rep,
				'found'     => true,
				'ambiguous' => false,
				'unsafe'    => false,
			);
		}
		// WooCommerce gallery CSV.
		if ( '_product_image_gallery' === $key ) {
			$has = self::id_list_contains( $raw_t, $ctx['dup_id'] );
			return array(
				'value'     => ( $has && $can_rep ) ? self::replace_in_id_list( $raw_t, $ctx['dup_id'], $ctx['orig_id'] ) : $raw,
				'changed'   => $has && $can_rep,
				'found'     => $has,
				'ambiguous' => false,
				'unsafe'    => false,
			);
		}

		return self::process_value( $raw, $ctx, $do_replace, true, self::is_image_like_key( $key ) );
	}

	/* ---------------------------------------------------------------------
	 * Database search (read-only)
	 * ------------------------------------------------------------------ */

	/**
	 * Find every stored location that references the attachment.
	 *
	 * @return array total, truncated, locations[]
	 */
	public static function find_all_references( $attachment_id ) {
		global $wpdb;

		$attachment_id = (int) $attachment_id;
		$report        = array(
			'total'     => 0,
			'truncated' => false,
			'locations' => array(),
		);

		if ( ! $attachment_id ) {
			return $report;
		}
		$ctx = self::build_context( $attachment_id, 0 );
		if ( empty( $ctx['valid'] ) ) {
			return $report;
		}

		$limit = 2000;
		$like  = array(); // LIKE fragments (without the surrounding %).
		foreach ( $ctx['dup_stems'] as $stem ) {
			$p = ( '' !== $ctx['dup_dir'] ? $ctx['dup_dir'] . '/' : '' ) . $stem;
			if ( '' !== $ctx['dup_dir'] ) {
				$like[] = $p;
				$like[] = str_replace( '/', '\\/', $p );
			} else {
				$like[] = $stem . '.' . $ctx['dup_ext'];
			}
		}
		$id      = (string) $attachment_id;
		$id_like = array(
			'wp-image-' . $id,
			'attachment_' . $id,
			'"id":' . $id,
			'"id":"' . $id . '"',
			'"mediaId":' . $id,
			'"attachment_id":' . $id,
			'i:' . $id . ';',
			's:' . strlen( $id ) . ':"' . $id . '";',
		);
		$like    = array_values( array_unique( array_merge( $like, $id_like ) ) );

		// Contextual (ids list) patterns.
		$ctx_like = array(
			array( 'wp:gallery', $id ),
			array( '[gallery', $id ),
			array( '[playlist', $id ),
		);

		$excluded_types = array( 'revision', 'attachment', 'auto-draft', 'customize_changeset', 'oembed_cache', 'nav_menu_item' );

		// 1) Posts (post_content).
		$conds  = array();
		$params = array();
		foreach ( $like as $frag ) {
			$conds[]  = 'post_content LIKE %s';
			$params[] = '%' . $wpdb->esc_like( $frag ) . '%';
		}
		foreach ( $ctx_like as $pair ) {
			$conds[]  = '(post_content LIKE %s AND post_content LIKE %s)';
			$params[] = '%' . $wpdb->esc_like( $pair[0] ) . '%';
			$params[] = '%' . $wpdb->esc_like( $pair[1] ) . '%';
		}
		$type_ph = implode( ',', array_fill( 0, count( $excluded_types ), '%s' ) );
		$sql     = "SELECT ID, post_title, post_type, post_status, post_content FROM {$wpdb->posts} WHERE post_type NOT IN ({$type_ph}) AND post_status <> 'auto-draft' AND (" . implode( ' OR ', $conds ) . ') LIMIT ' . ( $limit + 1 );
		$rows    = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $excluded_types, $params ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Query text is fixed SQL plus the plugin's own escaped table names and %s/%d placeholders; all values are bound through $wpdb->prepare().
		if ( is_array( $rows ) ) {
			if ( count( $rows ) > $limit ) {
				$report['truncated'] = true;
				$rows                = array_slice( $rows, 0, $limit );
			}
			foreach ( $rows as $row ) {
				$r = self::process_value( (string) $row->post_content, $ctx, false, true, false );
				$t = self::transform_text( (string) $row->post_content, $ctx, false, true );
				if ( ! $t[1] && ! $r['found'] ) {
					continue;
				}
				$report['locations'][] = array(
					'source'      => 'post_content',
					'kind'        => 'post_content',
					'post_id'     => (int) $row->ID,
					'meta_id'     => 0,
					'term_id'     => 0,
					'option_name' => '',
					'post_title'  => '' !== (string) $row->post_title ? $row->post_title : sprintf( 'Post #%d', $row->ID ),
					'post_type'   => $row->post_type,
					'post_status' => $row->post_status,
					'field_name'  => 'post_content',
					'ambiguous'   => false,
					'unsafe'      => false,
				);
			}
		}

		// 2) Post meta.
		$conds  = array( "(m.meta_key IN ('_thumbnail_id') AND m.meta_value = %s)", '(m.meta_key = %s AND FIND_IN_SET(%s, m.meta_value))', '(m.meta_value = %s)' );
		$params = array( $id, '_product_image_gallery', $id, $id );
		foreach ( $like as $frag ) {
			$conds[]  = 'm.meta_value LIKE %s';
			$params[] = '%' . $wpdb->esc_like( $frag ) . '%';
		}
		$type_ph = implode( ',', array_fill( 0, count( $excluded_types ), '%s' ) );
		$sql     = "SELECT m.meta_id, m.post_id, m.meta_key, m.meta_value, p.post_title, p.post_type, p.post_status FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.post_type NOT IN ({$type_ph}) AND p.post_status <> 'auto-draft' AND m.meta_key NOT IN ('_wp_attached_file','_wp_attachment_metadata','_edit_lock','_edit_last','_wp_old_slug') AND m.meta_key NOT LIKE %s AND (" . implode( ' OR ', $conds ) . ') LIMIT ' . ( $limit + 1 );
		$rows    = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $excluded_types, array( $wpdb->esc_like( '_pixgoo_' ) . '%' ), $params ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Query text is fixed SQL plus the plugin's own escaped table names and %s/%d placeholders; all values are bound through $wpdb->prepare().
		if ( is_array( $rows ) ) {
			if ( count( $rows ) > $limit ) {
				$report['truncated'] = true;
				$rows                = array_slice( $rows, 0, $limit );
			}
			foreach ( $rows as $row ) {
				$r = self::process_stored_value( $row->meta_key, (string) $row->meta_value, $ctx, false );
				if ( ! $r['found'] && ! $r['ambiguous'] ) {
					continue;
				}
				$report['locations'][] = array(
					'source'      => 'postmeta',
					'kind'        => 'postmeta',
					'post_id'     => (int) $row->post_id,
					'meta_id'     => (int) $row->meta_id,
					'term_id'     => 0,
					'option_name' => '',
					'post_title'  => '' !== (string) $row->post_title ? $row->post_title : sprintf( 'Post #%d', $row->post_id ),
					'post_type'   => $row->post_type,
					'post_status' => $row->post_status,
					'field_name'  => $row->meta_key,
					'ambiguous'   => (bool) $r['ambiguous'] && ! $r['found'],
					'unsafe'      => (bool) $r['unsafe'],
				);
			}
		}

		// 3) Term meta.
		$conds  = array( '(m.meta_key = %s AND m.meta_value = %s)', '(m.meta_value = %s)' );
		$params = array( 'thumbnail_id', $id, $id );
		foreach ( $like as $frag ) {
			$conds[]  = 'm.meta_value LIKE %s';
			$params[] = '%' . $wpdb->esc_like( $frag ) . '%';
		}
		$sql  = "SELECT m.meta_id, m.term_id, m.meta_key, m.meta_value, t.name FROM {$wpdb->termmeta} m LEFT JOIN {$wpdb->terms} t ON t.term_id = m.term_id WHERE (" . implode( ' OR ', $conds ) . ') LIMIT ' . ( $limit + 1 );
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Query text is fixed SQL plus the plugin's own escaped table names and %s/%d placeholders; all values are bound through $wpdb->prepare().
		if ( is_array( $rows ) ) {
			if ( count( $rows ) > $limit ) {
				$report['truncated'] = true;
			}
			foreach ( array_slice( $rows, 0, $limit ) as $row ) {
				$r = self::process_stored_value( $row->meta_key, (string) $row->meta_value, $ctx, false );
				if ( ! $r['found'] && ! $r['ambiguous'] ) {
					continue;
				}
				$report['locations'][] = array(
					'source'      => 'termmeta',
					'kind'        => 'termmeta',
					'post_id'     => 0,
					'meta_id'     => (int) $row->meta_id,
					'term_id'     => (int) $row->term_id,
					'option_name' => '',
					'post_title'  => ! empty( $row->name ) ? $row->name : sprintf( 'Term #%d', $row->term_id ),
					'post_type'   => 'term',
					'post_status' => '',
					'field_name'  => $row->meta_key,
					'ambiguous'   => (bool) $r['ambiguous'] && ! $r['found'],
					'unsafe'      => (bool) $r['unsafe'],
				);
			}
		}

		// 4) Options.
		$conds  = array( "(option_name IN ('site_icon','site_logo') AND option_value = %s)" );
		$params = array( $id );
		foreach ( $like as $frag ) {
			$conds[]  = 'option_value LIKE %s';
			$params[] = '%' . $wpdb->esc_like( $frag ) . '%';
		}
		$sql  = "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT IN ('cron','rewrite_rules') AND (" . implode( ' OR ', $conds ) . ') LIMIT ' . ( $limit + 1 );
		$pre  = array(
			$wpdb->esc_like( '_transient_' ) . '%',
			$wpdb->esc_like( '_site_transient_' ) . '%',
			$wpdb->esc_like( 'pixgoo_' ) . '%',
		);
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $pre, $params ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Query text is fixed SQL plus the plugin's own escaped table names and %s/%d placeholders; all values are bound through $wpdb->prepare().
		if ( is_array( $rows ) ) {
			if ( count( $rows ) > $limit ) {
				$report['truncated'] = true;
			}
			foreach ( array_slice( $rows, 0, $limit ) as $row ) {
				$r = self::process_stored_value( $row->option_name, (string) $row->option_value, $ctx, false );
				if ( ! $r['found'] && ! $r['ambiguous'] ) {
					continue;
				}
				$report['locations'][] = array(
					'source'      => 'option',
					'kind'        => 'option',
					'post_id'     => 0,
					'meta_id'     => 0,
					'term_id'     => 0,
					'option_name' => $row->option_name,
					'post_title'  => __( 'Site option', 'wpcodely-image-optimizer' ),
					'post_type'   => 'option',
					'post_status' => '',
					'field_name'  => $row->option_name,
					'ambiguous'   => (bool) $r['ambiguous'] && ! $r['found'],
					'unsafe'      => (bool) $r['unsafe'],
				);
			}
		}

		$report['total'] = count( $report['locations'] );
		return $report;
	}
}
