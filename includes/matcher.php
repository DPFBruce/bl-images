<?php
/**
 * Source matcher — finds where images WITHOUT provenance came from.
 *
 * For each such image (published ones first):
 *   1. Name clues first, no network: likely DPF's own (skipped, to be marked in
 *      Library), stock agencies (Shutterstock, Getty…), news/wire (NYT, AP…).
 *   2. Exact file match: the SHA-1 of our file (and of the original it was made
 *      from) looked up on Wikimedia Commons, which indexes every file's SHA-1.
 *   3. Visual match: a name search on Commons (then Openverse), keeping only
 *      results of the same shape, and comparing each one's 64-bit visual
 *      fingerprint (dHash) with ours.
 *
 * Certain matches (exact file, or a near-identical picture of the same shape)
 * under an allowed license are recorded as provenance automatically. Anything
 * less certain waits in "Needs your review". Every result is kept per image in
 * _bl_img_match + _bl_img_match_status, so a run can stop and resume any time.
 * It works in the background (WP-Cron) and, faster, while the page is open.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'BL_IMG_MATCH_OPT', 'bl_img_match_job' );

function bl_img_match_statuses() {
	return array(
		'matched'    => 'Found & recorded',
		'review'     => 'Needs your review',
		'blocked'    => 'Found — license not allowed',
		'stock'      => 'Stock agency — verify license',
		'news'       => 'News / wire photo — replace',
		'likely_dpf' => 'Probably DPF’s own — mark in Library',
		'none'       => 'No match found',
		'rejected'   => 'Rejected by you',
		'error'      => 'Error (will retry)',
		'dpf_marked' => 'Marked DPF-owned',
	);
}

function bl_img_match_state() {
	$s = get_option( BL_IMG_MATCH_OPT, array() );
	return wp_parse_args( is_array( $s ) ? $s : array(), array(
		'running'        => false,
		'background'     => true,
		'skip_likely'    => true,
		'processed'      => 0,
		'started'        => '',
		'last_run'       => '',
		'ov_pause_until' => 0,
		'pause_until'    => 0,
		'last_error'     => '',
	) );
}

function bl_img_match_save_state( $s ) {
	update_option( BL_IMG_MATCH_OPT, $s, false );
}

/* ------------------------------------------------------------------ *
 *  Name clues
 * ------------------------------------------------------------------ */

function bl_img_match_name_class( $id ) {
	$hay   = strtolower( basename( (string) get_post_meta( $id, '_wp_attached_file', true ) ) . ' ' . get_the_title( $id ) );
	$stock = array( 'shutterstock', 'gettyimages', 'getty-images', 'getty_images', 'istock', 'adobestock', 'adobe-stock', 'adobe_stock', 'dreamstime', 'depositphotos', '123rf', 'alamy', 'bigstock', 'stocksy', 'pond5', 'envato' );
	$news  = array( 'superjumbo', '-jumbo', 'merlin_', 'nytimes', 'nyt-', 'nyt_', 'latimes', 'la-times', 'ap-photo', 'ap_photo', 'apphoto', 'reuters', 'afp-', 'afp_', 'washingtonpost', 'wapo', 'sfchronicle', 'sacbee', 'propublica', 'theguardian', 'bbc-', 'npr-', 'cnn-', 'abc7', 'ktla', 'kqed' );
	foreach ( $stock as $t ) {
		if ( false !== strpos( $hay, $t ) ) {
			return array( 'stock', $t );
		}
	}
	foreach ( $news as $t ) {
		if ( false !== strpos( $hay, $t ) ) {
			return array( 'news', $t );
		}
	}
	return array( '', '' );
}

/** A search query from the file name / title, or '' when it's just camera noise. */
function bl_img_match_query( $id ) {
	$cands = array( get_the_title( $id ), pathinfo( (string) get_post_meta( $id, '_wp_attached_file', true ), PATHINFO_FILENAME ) );
	$noise = array( 'img', 'dsc', 'dscn', 'dcim', 'pxl', 'mvimg', 'image', 'images', 'photo', 'photos', 'pic', 'picture', 'copy', 'final', 'edited', 'edit', 'web', 'sq', 'crop', 'cropped', 'resized', 'min', 'scaled', 'hd', 'hires', 'lores', 'large', 'small', 'medium', 'thumb', 'thumbnail', 'screen', 'shot', 'screenshot', 'jpg', 'jpeg', 'png', 'webp', 'gif', 'untitled', 'new', 'version', 'v', 'file', 'download', 'unnamed', 'the', 'and', 'of', 'a', 'an', 'in', 'on', 'at', 'to', 'for' );
	$best  = '';
	foreach ( $cands as $raw ) {
		$t = html_entity_decode( (string) $raw, ENT_QUOTES, 'UTF-8' );
		$t = preg_replace( array( '/-\d+x\d+$/', '/-scaled$/', '/-e\d{10,}$/', '/\.(jpe?g|png|gif|webp)$/i' ), '', $t );
		$t = preg_replace( '/[_\-\.\(\)\[\],]+/', ' ', $t );
		$t = preg_replace( '/(?<=[a-z]{3})(?=[A-Z])/', ' ', $t ); // camelCase → words, but keep "ToForest", "DeWine", "McNally"
		$words = array();
		foreach ( preg_split( '/\s+/', trim( $t ) ) as $w ) {
			$lw = strtolower( $w );
			if ( '' === $lw || in_array( $lw, $noise, true ) ) {
				continue;
			}
			if ( preg_match( '/^(19|20)\d\d$/', $lw ) ) {
				$words[] = $lw; // a year is useful
				continue;
			}
			if ( preg_match( '/\d/', $lw ) || strlen( $lw ) < 2 ) {
				continue; // ids, counters, camera numbers
			}
			$words[] = $w;
		}
		$alpha = array_filter( $words, function ( $w ) { return ! preg_match( '/^\d+$/', $w ); } );
		if ( count( $alpha ) >= 2 && strlen( implode( '', $alpha ) ) >= 8 ) {
			$q = implode( ' ', array_slice( $words, 0, 8 ) );
			if ( strlen( $q ) > strlen( $best ) ) {
				$best = $q;
			}
		}
	}
	return $best;
}

/**
 * Up to three searches, most specific first: the full cleaned name, the name
 * without filler words ("Photo", "Govt", "DPF Supporter", state names…), and
 * just the first two name words (usually a person's name). Commons requires
 * every word to match, so extra words from file names otherwise find nothing.
 */
function bl_img_match_queries( $id ) {
	$q = bl_img_match_query( $id );
	if ( '' === $q ) {
		return array();
	}
	$filler = array( 'photo', 'photos', 'govt', 'government', 'gov', 'us', 'usa', 'official', 'portrait', 'headshot', 'dpf', 'supporter', 'board', 'member', 'cropped', 'crop', 'ed', 'rev', 'mobile', 'desktop', 'sq', 'com', 'org', 'net', 'tdoc', 'cdcr', 'doc', 'ap', 'nyt', 'credit', 'courtesy', 'square', 'format', 'image', 'pic', 'new', 'updated', 'final', 'prof', 'dr', 'mr', 'ms', 'mrs', 'jr', 'sr', 'gov', 'governor', 'sen', 'senator', 'rep', 'judge', 'justice', 'fr', 'father', 'sister', 'rabbi', 'pastor', 'reverend', 'da', 'district', 'attorney', 'wash',
		'alabama', 'al', 'texas', 'tx', 'ohio', 'oh', 'california', 'ca', 'florida', 'fl', 'virginia', 'va', 'oklahoma', 'ok', 'georgia', 'ga', 'tennessee', 'tn', 'arizona', 'az', 'louisiana', 'la', 'missouri', 'mo', 'indiana', 'south', 'carolina', 'sc', 'nc', 'idaho', 'utah', 'nevada', 'nv' );
	$words = array_values( array_filter( preg_split( '/[\s:;—–]+/u', $q ), function ( $w ) { return '' !== $w; } ) );
	$clean = array_values( array_filter( $words, function ( $w ) use ( $filler ) { return ! in_array( strtolower( trim( $w, ".,'`\"" ) ), $filler, true ); } ) );
	$out   = array( $q );
	if ( count( $clean ) >= 2 ) {
		$out[] = implode( ' ', $clean );
		$names = array_values( array_filter( $clean, function ( $w ) { return preg_match( '/^[A-Z]/u', $w ) && ! preg_match( '/^(19|20)\d\d$/', $w ); } ) );
		if ( count( $names ) >= 2 ) {
			$n     = count( $names ); // a person's name usually ENDS the title ("… District Attorney George Gascon")
			$out[] = $names[ $n - 2 ] . ' ' . $names[ $n - 1 ];
		}
	}
	return array_values( array_unique( array_map( 'trim', $out ) ) );
}

/** Local files whose exact bytes might exist on Commons (current file, pre-"-scaled" original, pre-WebP original). */
function bl_img_match_local_files( $id ) {
	$out  = array();
	$file = get_attached_file( $id );
	if ( $file && file_exists( $file ) ) {
		$out[] = $file;
		$meta  = wp_get_attachment_metadata( $id );
		if ( ! empty( $meta['original_image'] ) && file_exists( dirname( $file ) . '/' . $meta['original_image'] ) ) {
			$out[] = dirname( $file ) . '/' . $meta['original_image'];
		}
	}
	$conv = (string) get_post_meta( $id, '_bl_img_converted_from', true );
	if ( $conv ) {
		$up = wp_upload_dir( null, false );
		$cf = trailingslashit( $up['basedir'] ) . ltrim( $conv, '/' );
		if ( file_exists( $cf ) ) {
			$out[] = $cf;
		}
	}
	return array_values( array_unique( $out ) );
}

/* ------------------------------------------------------------------ *
 *  Remote lookups
 * ------------------------------------------------------------------ */

function bl_img_commons_title_by_sha1( $sha1 ) {
	$r = bl_img_http_get( BL_IMG_WM_API . '?' . http_build_query( array( 'action' => 'query', 'list' => 'allimages', 'aisha1' => $sha1, 'ailimit' => 1, 'format' => 'json', 'formatversion' => 2 ) ), array( 'timeout' => 12 ) );
	if ( is_wp_error( $r ) ) {
		return '';
	}
	if ( 429 === (int) wp_remote_retrieve_response_code( $r ) ) {
		throw new RuntimeException( 'Rate-limited by Wikimedia — pausing, will retry' );
	}
	$d = json_decode( wp_remote_retrieve_body( $r ), true );
	return ! empty( $d['query']['allimages'][0]['title'] ) ? (string) $d['query']['allimages'][0]['title'] : '';
}

/** Commons search results (ANY license — blocked ones are reported too). */
function bl_img_match_search_commons( $q ) {
	$r = bl_img_http_get( BL_IMG_WM_API . '?' . http_build_query( array(
		'action'                => 'query',
		'generator'             => 'search',
		'gsrsearch'             => $q . ' filetype:bitmap',
		'gsrnamespace'          => 6,
		'gsrlimit'              => 8,
		'prop'                  => 'imageinfo',
		'iiprop'                => 'url|size|mime|extmetadata',
		'iiurlwidth'            => 320,
		'iiextmetadatalanguage' => 'en',
		'iiextmetadatafilter'   => BL_IMG_WM_EXT,
		'format'                => 'json',
		'formatversion'         => 2,
	) ), array( 'timeout' => 15 ) );
	if ( is_wp_error( $r ) ) {
		return array();
	}
	if ( 429 === (int) wp_remote_retrieve_response_code( $r ) ) {
		throw new RuntimeException( 'Rate-limited by Wikimedia — pausing, will retry' );
	}
	$d   = json_decode( wp_remote_retrieve_body( $r ), true );
	$out = array();
	foreach ( (array) ( isset( $d['query']['pages'] ) ? $d['query']['pages'] : array() ) as $p ) {
		$it = bl_img_wm_normalize( $p );
		if ( $it ) {
			unset( $it['raw'] );
			$out[] = $it;
		}
	}
	return $out;
}

function bl_img_match_search_openverse( $q, &$state ) {
	if ( ! bl_img_setting( 'src_openverse' ) || (int) $state['ov_pause_until'] > time() ) {
		return array();
	}
	$r = bl_img_http_get( BL_IMG_OV_API . '?' . http_build_query( array( 'q' => $q, 'page_size' => 10, 'mature' => 'false', 'excluded_source' => implode( ',', bl_img_ov_excluded_sources() ) ) ), array( 'timeout' => 15 ) );
	if ( is_wp_error( $r ) ) {
		return array();
	}
	if ( 429 === (int) wp_remote_retrieve_response_code( $r ) ) {
		$state['ov_pause_until'] = time() + HOUR_IN_SECONDS; // rate-limited: Commons only for an hour
		return array();
	}
	$d   = json_decode( wp_remote_retrieve_body( $r ), true );
	$out = array();
	foreach ( (array) ( isset( $d['results'] ) ? $d['results'] : array() ) as $row ) {
		$it = bl_img_ov_normalize( $row );
		if ( $it ) {
			unset( $it['raw'] );
			$out[] = $it;
		}
	}
	return $out;
}

/**
 * dHash of a remote thumbnail. When its shape differs from ours (a crop), also
 * returns hashes of crops of it at OUR shape — top / centre / bottom (or left /
 * centre / right) — so a cropped copy can still be recognised. Throws on 429.
 */
function bl_img_remote_dhashes( $url, $target_ar ) {
	if ( ! $url ) {
		return array( 'full' => '', 'crops' => array() );
	}
	$tmp  = wp_tempnam( 'bl-img-cand' );
	$r    = wp_safe_remote_get( $url, array( 'timeout' => 12, 'stream' => true, 'filename' => $tmp, 'limit_response_size' => 4 * 1048576, 'user-agent' => bl_img_user_agent_header() ) );
	$code = is_wp_error( $r ) ? 0 : (int) wp_remote_retrieve_response_code( $r );
	if ( 429 === $code || 503 === $code ) {
		@unlink( $tmp );
		throw new RuntimeException( 'Rate-limited by ' . wp_parse_url( $url, PHP_URL_HOST ) . ' — pausing, will retry' );
	}
	$out = array( 'full' => '', 'crops' => array() );
	$im  = 200 === $code ? @imagecreatefromstring( (string) file_get_contents( $tmp ) ) : false;
	@unlink( $tmp );
	if ( ! $im ) {
		return $out;
	}
	$w = imagesx( $im );
	$h = imagesy( $im );
	$out['full'] = bl_img_dhash_gd( $im, 0, 0, $w, $h );
	if ( $target_ar && $w && $h ) {
		$car = $w / $h;
		if ( abs( $car - $target_ar ) / $target_ar > 0.02 ) {
			if ( $car < $target_ar ) { // candidate is taller: slide a full-width window down it
				$ch = (int) round( $w / $target_ar );
				foreach ( array( 0, 0.5, 1 ) as $f ) {
					$out['crops'][] = bl_img_dhash_gd( $im, 0, (int) round( ( $h - $ch ) * $f ), $w, $ch );
				}
			} else {                  // candidate is wider: slide a full-height window across it
				$cw = (int) round( $h * $target_ar );
				foreach ( array( 0, 0.5, 1 ) as $f ) {
					$out['crops'][] = bl_img_dhash_gd( $im, (int) round( ( $w - $cw ) * $f ), 0, $cw, $h );
				}
			}
		}
	}
	return $out;
}

/* ------------------------------------------------------------------ *
 *  One image
 * ------------------------------------------------------------------ */

function bl_img_match_one( $id, &$state ) {
	bl_img_raise_limits();
	$res = array( 'checked_at' => bl_img_now_utc(), 'query' => '', 'method' => '', 'reason' => '', 'candidates' => array() );
	$set = function ( $status ) use ( $id, &$res ) {
		update_post_meta( $id, '_bl_img_match', $res );
		update_post_meta( $id, '_bl_img_match_status', $status );
		return $status;
	};

	if ( get_post_meta( $id, '_bl_img_ledger_id', true ) ) {
		return $set( 'dpf_marked' === get_post_meta( $id, '_bl_img_match_status', true ) ? 'dpf_marked' : 'matched' );
	}
	if ( $state['skip_likely'] ) {
		$why = bl_img_likely_dpf_reasons( $id );
		if ( $why ) {
			$res['reason'] = implode( '; ', $why );
			return $set( 'likely_dpf' );
		}
	}
	list( $cls, $token ) = bl_img_match_name_class( $id );
	if ( $cls ) {
		$res['reason'] = 'File name contains “' . $token . '”';
		return $set( $cls );
	}

	// 1. Exact file on Commons.
	foreach ( bl_img_match_local_files( $id ) as $f ) {
		$title = bl_img_commons_title_by_sha1( sha1_file( $f ) );
		if ( $title ) {
			$res['method']     = 'exact';
			$res['candidates'] = array( array( 'source' => 'wikimedia', 'source_id' => $title, 'title' => $title, 'distance' => 0, 'exact' => true ) );
			$a = bl_img_match_adopt( $id, 'wikimedia', $title, 'exact file match (identical SHA-1 on Wikimedia Commons)', 0, null );
			if ( is_wp_error( $a ) ) {
				$res['reason'] = $a->get_error_message();
				return $set( 'review' );
			}
			return $set( $a['status'] );
		}
	}

	// 2. Visual match via name searches (most specific first).
	$queries      = bl_img_match_queries( $id );
	$res['query'] = $queries ? implode( ' | ', $queries ) : '';
	if ( ! $queries ) {
		$res['reason'] = 'File name gives nothing to search for';
		return $set( 'none' );
	}
	$q    = $queries[0];
	$ours = (string) get_post_meta( $id, '_bl_img_dhash', true );
	if ( 16 !== strlen( $ours ) ) {
		$ours = bl_img_dhash( $id );
		if ( $ours ) {
			update_post_meta( $id, '_bl_img_dhash', $ours );
		}
	}
	$pop = bl_img_hash_popcount( $ours );
	if ( 16 !== strlen( $ours ) || $pop < 6 || $pop > 58 ) {
		$res['reason'] = 'Image too plain to compare visually';
		return $set( 'none' );
	}
	$meta = wp_get_attachment_metadata( $id );
	$ar   = ! empty( $meta['width'] ) && ! empty( $meta['height'] ) ? $meta['width'] / $meta['height'] : 0;

	$score = function ( $items ) use ( $ours, $ar ) {
		$out = array();
		foreach ( array_slice( $items, 0, 12 ) as $it ) {
			$car = ! empty( $it['width'] ) && ! empty( $it['height'] ) ? $it['width'] / $it['height'] : 0;
			$ard = $ar && $car ? abs( $car - $ar ) / $ar : 0;
			if ( $ard > 0.45 ) {
				continue; // far too different in shape to be a crop of the same picture
			}
			$hs = bl_img_remote_dhashes( $it['thumb'], $ar );
			if ( ! $hs['full'] ) {
				continue;
			}
			$d       = bl_img_hash_distance( $ours, $hs['full'] );
			$cropped = false;
			foreach ( $hs['crops'] as $ch ) {
				$cd = bl_img_hash_distance( $ours, $ch );
				if ( $cd < $d ) {
					$d       = $cd;
					$cropped = true;
				}
			}
			$out[] = array(
				'source'        => $it['source'],
				'source_id'     => $it['source_id'],
				'title'         => $it['title'],
				'creator'       => $it['creator'],
				'provider_name' => $it['provider_name'],
				'landing_url'   => $it['landing_url'],
				'thumb'         => $it['thumb'],
				'license'       => $it['license']['short'],
				'tier'          => $it['license']['tier'],
				'allowed'       => bl_img_license_allowed( $it['license'] ),
				'distance'      => $d,
				'aspect_diff'   => round( $ard, 4 ),
				'cropped'       => $cropped,
			);
		}
		return $out;
	};
	$seen  = array();
	$items = array();
	foreach ( $queries as $qq ) {
		foreach ( bl_img_match_search_commons( $qq ) as $it ) {
			if ( ! isset( $seen[ $it['uid'] ] ) ) {
				$seen[ $it['uid'] ] = 1;
				$items[]            = $it;
			}
		}
		if ( count( $items ) >= 8 ) {
			break;
		}
	}
	$found = $score( $items );
	$bestd = $found ? min( wp_list_pluck( $found, 'distance' ) ) : 64;
	if ( $bestd > 3 ) {
		$found = array_merge( $found, $score( bl_img_match_search_openverse( isset( $queries[1] ) ? $queries[1] : $q, $state ) ) );
	}
	usort( $found, function ( $a, $b ) { return $a['distance'] - $b['distance']; } );
	$found             = array_values( array_filter( $found, function ( $c ) { return $c['distance'] <= 12; } ) );
	$res['candidates'] = array_slice( $found, 0, 3 );
	$res['method']     = 'visual';
	if ( ! $found ) {
		$res['reason'] = 'No visually matching image found';
		return $set( 'none' );
	}
	$best = $found[0];
	if ( $best['distance'] <= 2 && $best['aspect_diff'] <= 0.015 && empty( $best['cropped'] ) ) {
		$a = bl_img_match_adopt( $id, $best['source'], $best['source_id'], 'visual match (fingerprint distance ' . $best['distance'] . '/64, same shape) via name search “' . $q . '”', $best['distance'], null );
		if ( is_wp_error( $a ) ) {
			$res['reason'] = $a->get_error_message();
			return $set( 'review' );
		}
		return $set( $a['status'] );
	}
	if ( $best['distance'] <= 10 ) {
		$res['reason'] = ! empty( $best['cropped'] ) ? 'Looks like a crop of this image — please compare' : 'Similar image found — please compare';
		return $set( 'review' );
	}
	$res['reason'] = 'Only distant look-alikes found';
	return $set( 'none' );
}

/* ------------------------------------------------------------------ *
 *  Record provenance from a match
 * ------------------------------------------------------------------ */

function bl_img_match_adopt( $id, $source, $source_id, $method, $distance, $confirmed_by ) {
	if ( get_post_meta( $id, '_bl_img_ledger_id', true ) ) {
		return new WP_Error( 'has', 'This image already has provenance.' );
	}
	$it = bl_img_source_detail( $source, $source_id );
	if ( is_wp_error( $it ) ) {
		return $it;
	}
	$lic = $it['license'];
	if ( ! bl_img_license_allowed( $lic ) ) {
		update_post_meta( $id, '_bl_img_blocked_license', $lic['name'] );
		update_post_meta( $id, '_bl_img_match_status', 'blocked' );
		bl_img_ledger_append( 'match_blocked', array( 'source_page' => $it['landing_url'], 'license' => $lic['name'], 'method' => $method ), $id );
		return array( 'status' => 'blocked', 'license' => $lic['name'] );
	}
	$post     = get_post( $id );
	$uploader = $post->post_author ? get_userdata( $post->post_author ) : null;
	$file     = get_attached_file( $id );
	$cur_sha  = $file && file_exists( $file ) ? hash_file( 'sha256', $file ) : '';
	$prov_id  = wp_generate_uuid4();
	list( $rel, $api_sha ) = bl_img_vault_put( 'items/' . $id, 'source-api-response-at-match.json', $it['api_response'] );
	$files = array( 'source-api-response-at-match.json' => $api_sha );
	$kind  = ( isset( $it['category'] ) && in_array( $it['category'], array( 'illustration', 'digitized_artwork' ), true ) ) ? 'Image' : 'Photo';
	$cred  = bl_img_build_credit( array( 'title' => $it['title'], 'creator' => $it['creator'], 'creator_url' => $it['creator_url'], 'source_name' => $it['provider_name'], 'source_url' => $it['landing_url'], 'license' => $lic, 'attribution_override' => $it['attribution_override'], 'copyright_notice' => '', 'kind' => $kind ) );
	$who   = $confirmed_by ? $confirmed_by['user_name'] : '';
	$meta  = array(
		'_bl_img_provenance_id'     => $prov_id,
		'_bl_img_source_uid'        => $it['uid'],
		'_bl_img_source'            => $it['source'],
		'_bl_img_source_id'         => $it['source_id'],
		'_bl_img_provider'          => $it['provider'],
		'_bl_img_source_name'       => $it['provider_name'],
		'_bl_img_source_url'        => $it['landing_url'],
		'_bl_img_file_url'          => $it['file_url'],
		'_bl_img_tier'              => $lic['tier'],
		'_bl_img_license_key'       => $lic['key'],
		'_bl_img_license_version'   => $lic['version'],
		'_bl_img_license_name'      => $lic['name'],
		'_bl_img_license_short'     => $lic['short'],
		'_bl_img_license_url'       => $lic['url'],
		'_bl_img_license_legal_url' => $lic['legal_url'],
		'_bl_img_creator'           => $cred['creator'],
		'_bl_img_creator_url'       => $it['creator_url'],
		'_bl_img_credit_line'       => $cred['credit_line'],
		'_bl_img_attribution'       => $cred['attribution'],
		'_bl_img_attribution_html'  => $cred['attrib_html'],
		'_bl_img_rights'            => $cred['rights'],
		'_bl_img_origin'            => 'Pre-existing library image (uploaded ' . substr( $post->post_date, 0, 10 ) . '); source found on ' . $it['provider_name'] . ' by (BL) Images on ' . gmdate( 'Y-m-d' ) . ' — ' . $method . ( $who ? '; confirmed by ' . $who : '' ),
		'_bl_img_imported_at'       => mysql2date( 'Y-m-d\TH:i:s\Z', $post->post_date_gmt, false ),
		'_bl_img_imported_by'       => (int) $post->post_author,
		'_bl_img_imported_by_login' => $uploader ? $uploader->user_login : '',
		'_bl_img_imported_by_name'  => $uploader ? $uploader->display_name : '',
		'_bl_img_file_sha256'       => $cur_sha,
		'_bl_img_match_status'      => 'matched',
	);
	foreach ( $meta as $k => $v ) {
		update_post_meta( $id, $k, $v );
	}
	update_post_meta( $id, '_bl_img_restrictions', (array) $it['restrictions'] );
	update_post_meta( $id, '_bl_img_evidence_files', $files );
	delete_post_meta( $id, '_bl_img_blocked_license' );
	if ( in_array( 'personality', array_map( 'strtolower', (array) $it['restrictions'] ), true ) && ! get_post_meta( $id, '_bl_img_people', true ) ) {
		update_post_meta( $id, '_bl_img_people', 'unknown' );
	}
	if ( '' === trim( (string) $post->post_excerpt ) ) {
		wp_update_post( array( 'ID' => $id, 'post_excerpt' => $cred['credit_line'] ) );
	}
	$l = bl_img_ledger_append( 'match_adopt', array(
		'provenance_id'   => $prov_id,
		'method'          => $method,
		'distance'        => (int) $distance,
		'source_uid'      => $it['uid'],
		'source_page'     => $it['landing_url'],
		'license'         => $lic['short'] . ( $lic['url'] ? ' ' . $lic['url'] : '' ),
		'creator'         => $cred['creator'],
		'file_sha256_now' => $cur_sha,
		'our_dhash'       => (string) get_post_meta( $id, '_bl_img_dhash', true ),
		'evidence_files'  => $files,
		'confirmed_by'    => $confirmed_by ? $confirmed_by['user_login'] : 'automatic (certain match)',
		'uploaded'        => $post->post_date_gmt,
	), $id, 0, $confirmed_by ? $confirmed_by : array( 'user_id' => 0, 'user_login' => 'system', 'user_name' => '(BL) Images matcher', 'ip' => '', 'ua' => '' ) );
	update_post_meta( $id, '_bl_img_ledger_id', $l['id'] );
	update_post_meta( $id, '_bl_img_ledger_hash', $l['hash'] );
	bl_img_wayback_queue( $id, $it['landing_url'] );
	return array( 'status' => 'matched', 'license' => $lic['short'] );
}

/* ------------------------------------------------------------------ *
 *  Queue / run
 * ------------------------------------------------------------------ */

function bl_img_match_next_id() {
	global $wpdb;
	return (int) $wpdb->get_var( "SELECT p.ID FROM {$wpdb->posts} p
		LEFT JOIN {$wpdb->postmeta} lg ON lg.post_id = p.ID AND lg.meta_key = '_bl_img_ledger_id'
		LEFT JOIN {$wpdb->postmeta} ms ON ms.post_id = p.ID AND ms.meta_key = '_bl_img_match_status'
		WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE 'image/%' AND p.post_mime_type <> 'image/svg+xml'
		AND lg.meta_id IS NULL AND ms.meta_id IS NULL
		ORDER BY ( CASE WHEN EXISTS (SELECT 1 FROM " . bl_img_usage_table() . ' u WHERE u.attachment_id = p.ID) THEN 0 ELSE 1 END ), p.ID DESC LIMIT 1' );
}

function bl_img_match_waiting() {
	global $wpdb;
	return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} p
		LEFT JOIN {$wpdb->postmeta} lg ON lg.post_id = p.ID AND lg.meta_key = '_bl_img_ledger_id'
		LEFT JOIN {$wpdb->postmeta} ms ON ms.post_id = p.ID AND ms.meta_key = '_bl_img_match_status'
		WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE 'image/%' AND p.post_mime_type <> 'image/svg+xml'
		AND lg.meta_id IS NULL AND ( ms.meta_id IS NULL OR ms.meta_value = 'error' )" );
}

/** Process images for up to $budget seconds. Safe to call from cron and the browser at once. */
function bl_img_match_step( $budget = 20 ) {
	$state = bl_img_match_state();
	if ( get_transient( 'bl_img_match_lock' ) ) {
		return bl_img_match_status( array( 'busy' => true ) );
	}
	if ( (int) $state['pause_until'] > time() ) {
		bl_img_match_schedule();
		return bl_img_match_status( array( 'busy' => true ) );
	}
	set_transient( 'bl_img_match_lock', 1, 90 );
	$t0      = microtime( true );
	$done    = array();
	$retried = false;
	while ( microtime( true ) - $t0 < $budget ) {
		$id = bl_img_match_next_id();
		if ( ! $id && ! $retried ) {
			$retried = true; // queue empty: give errored images (fewer than 3 failures) one more pass
			if ( bl_img_match_requeue( array( 'error' ) ) ) {
				continue;
			}
		}
		if ( ! $id ) {
			$state['running'] = false;
			break;
		}
		try {
			$status = bl_img_match_one( $id, $state );
		} catch ( RuntimeException $e ) {
			// Rate limit: not this image's fault. Leave it queued and back off for a few minutes.
			$state['pause_until'] = time() + 5 * MINUTE_IN_SECONDS;
			$state['last_error']  = $e->getMessage();
			delete_post_meta( $id, '_bl_img_match_status' );
			break;
		} catch ( Throwable $e ) {
			update_post_meta( $id, '_bl_img_match', array( 'checked_at' => bl_img_now_utc(), 'reason' => $e->getMessage(), 'candidates' => array() ) );
			$errs = (int) get_post_meta( $id, '_bl_img_match_errors', true ) + 1;
			update_post_meta( $id, '_bl_img_match_errors', $errs );
			update_post_meta( $id, '_bl_img_match_status', $errs >= 3 ? 'none' : 'error' );
			$state['last_error'] = '#' . $id . ': ' . $e->getMessage();
			$status = 'error';
		}
		$state['processed']++;
		$done[] = array( 'id' => $id, 'status' => $status, 'title' => html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' ) );
	}
	$state['last_run'] = bl_img_now_utc();
	bl_img_match_save_state( $state );
	delete_transient( 'bl_img_match_lock' );
	bl_img_match_schedule();
	return bl_img_match_status( array( 'done' => $done ) );
}

function bl_img_match_schedule() {
	$state = bl_img_match_state();
	if ( $state['running'] && $state['background'] && ! wp_next_scheduled( 'bl_img_match_cron' ) ) {
		wp_schedule_single_event( time() + 30, 'bl_img_match_cron' );
	}
}
add_action( 'bl_img_match_cron', function () {
	$state = bl_img_match_state();
	if ( $state['running'] ) {
		bl_img_match_step( 25 );
	}
} );

function bl_img_match_control( $in ) {
	$state = bl_img_match_state();
	foreach ( array( 'running', 'background', 'skip_likely' ) as $k ) {
		if ( isset( $in[ $k ] ) ) {
			$state[ $k ] = (bool) $in[ $k ];
		}
	}
	if ( ! empty( $in['running'] ) && ! $state['started'] ) {
		$state['started'] = bl_img_now_utc();
	}
	bl_img_match_save_state( $state );
	if ( ! $state['running'] ) {
		wp_clear_scheduled_hook( 'bl_img_match_cron' );
	}
	bl_img_match_schedule();
	return bl_img_match_status();
}

/** Put images in the given piles back in the queue (e.g. re-check "No match" later). */
function bl_img_match_requeue( $statuses ) {
	global $wpdb;
	$ok = array_intersect( (array) $statuses, array( 'none', 'rejected', 'likely_dpf', 'error', 'review', 'stock', 'news' ) );
	if ( ! $ok ) {
		return 0;
	}
	$in  = "'" . implode( "','", array_map( 'esc_sql', $ok ) ) . "'";
	$ids = $wpdb->get_col( "SELECT ms.post_id FROM {$wpdb->postmeta} ms LEFT JOIN {$wpdb->postmeta} lg ON lg.post_id = ms.post_id AND lg.meta_key = '_bl_img_ledger_id' WHERE ms.meta_key = '_bl_img_match_status' AND ms.meta_value IN ($in) AND lg.meta_id IS NULL" );
	foreach ( $ids as $id ) {
		delete_post_meta( (int) $id, '_bl_img_match_status' );
		if ( ! in_array( 'error', $ok, true ) ) {
			delete_post_meta( (int) $id, '_bl_img_match_errors' );
		}
	}
	return count( $ids );
}

function bl_img_match_status( $extra = array() ) {
	global $wpdb;
	$rows   = $wpdb->get_results( "SELECT ms.meta_value AS s, COUNT(*) AS n, SUM( CASE WHEN lg.meta_id IS NULL THEN 1 ELSE 0 END ) AS open_n FROM {$wpdb->postmeta} ms JOIN {$wpdb->posts} p ON p.ID = ms.post_id LEFT JOIN {$wpdb->postmeta} lg ON lg.post_id = ms.post_id AND lg.meta_key = '_bl_img_ledger_id' WHERE ms.meta_key = '_bl_img_match_status' AND p.post_type = 'attachment' GROUP BY ms.meta_value", ARRAY_A );
	$counts = array();
	foreach ( bl_img_match_statuses() as $k => $label ) {
		$counts[ $k ] = 0;
	}
	foreach ( $rows as $r ) {
		// "Found" piles count everything; work piles only count images still lacking provenance.
		$counts[ $r['s'] ] = in_array( $r['s'], array( 'matched', 'dpf_marked' ), true ) ? (int) $r['n'] : (int) $r['open_n'];
	}
	$state = bl_img_match_state();
	return array_merge( array(
		'state'   => $state,
		'waiting' => bl_img_match_waiting(),
		'counts'  => $counts,
		'labels'  => bl_img_match_statuses(),
		'ov_paused' => (int) $state['ov_pause_until'] > time(),
		'paused_for'=> max( 0, (int) $state['pause_until'] - time() ),
	), $extra );
}

function bl_img_match_list( $status, $page, $per = 30 ) {
	global $wpdb;
	$status = sanitize_key( $status );
	$open   = ! in_array( $status, array( 'matched', 'dpf_marked' ), true );
	$cond   = $open ? ' AND lg.meta_id IS NULL' : '';
	$total  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} ms LEFT JOIN {$wpdb->postmeta} lg ON lg.post_id = ms.post_id AND lg.meta_key = '_bl_img_ledger_id' WHERE ms.meta_key = '_bl_img_match_status' AND ms.meta_value = %s" . $cond, $status ) );
	$ids    = $wpdb->get_col( $wpdb->prepare( "SELECT ms.post_id FROM {$wpdb->postmeta} ms LEFT JOIN {$wpdb->postmeta} lg ON lg.post_id = ms.post_id AND lg.meta_key = '_bl_img_ledger_id' WHERE ms.meta_key = '_bl_img_match_status' AND ms.meta_value = %s" . $cond . ' ORDER BY ms.post_id DESC LIMIT %d OFFSET %d', $status, $per, ( max( 1, $page ) - 1 ) * $per ) );
	$rows   = array();
	foreach ( $ids as $id ) {
		$th     = wp_get_attachment_image_src( (int) $id, 'medium' );
		$m      = get_post_meta( (int) $id, '_bl_img_match', true );
		$rows[] = array(
			'id'      => (int) $id,
			'title'   => html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' ),
			'file'    => basename( (string) get_post_meta( $id, '_wp_attached_file', true ) ),
			'thumb'   => $th ? $th[0] : '',
			'used'    => bl_img_usage_count( (int) $id ),
			'license' => (string) get_post_meta( $id, '_bl_img_license_short', true ),
			'source'  => (string) get_post_meta( $id, '_bl_img_source_url', true ),
			'match'   => is_array( $m ) ? $m : array(),
		);
	}
	return array( 'rows' => $rows, 'total' => $total, 'page' => max( 1, $page ), 'per' => $per );
}

/** You confirmed a candidate from "Needs your review". */
function bl_img_match_accept( $id, $idx ) {
	$m = get_post_meta( $id, '_bl_img_match', true );
	if ( ! is_array( $m ) || empty( $m['candidates'][ $idx ] ) ) {
		return new WP_Error( 'nf', 'That candidate is no longer available.' );
	}
	$c = $m['candidates'][ $idx ];
	$a = bl_img_match_adopt( $id, $c['source'], $c['source_id'], 'visual match (fingerprint distance ' . (int) $c['distance'] . '/64) via name search “' . ( isset( $m['query'] ) ? $m['query'] : '' ) . '”', (int) $c['distance'], bl_img_current_actor() );
	if ( is_wp_error( $a ) ) {
		return $a;
	}
	return $a;
}

function bl_img_match_reject( $id ) {
	update_post_meta( $id, '_bl_img_match_status', 'rejected' );
	$m = get_post_meta( $id, '_bl_img_match', true );
	bl_img_ledger_append( 'match_reject', array( 'candidates' => is_array( $m ) && ! empty( $m['candidates'] ) ? wp_list_pluck( $m['candidates'], 'landing_url' ) : array() ), $id );
	return array( 'ok' => true );
}
