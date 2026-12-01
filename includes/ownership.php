<?php
/**
 * Bulk "Mark as DPF-owned" for images already in the library.
 *
 * Images DPF made or commissioned (Awards Dinner photos, webinar covers and
 * cards, staff photos, its own graphics) don't need a source search — they need
 * a person to say "these are ours". This gives that person:
 *   • a "likely ours" hint per image, with the reasons (file name, the page it's
 *     used on, the page it was uploaded to),
 *   • extra Library filters (upload month, used on a page titled…, likely ours),
 *   • one attestation recorded per image, in one batch, in the person's name.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** File-name / title fragments that usually mean "made by or for DPF". */
function bl_img_dpf_name_patterns() {
	return apply_filters( 'bl_images_dpf_name_patterns', array(
		'COVER_'        => 'webinar/cover artwork',
		'webinar'       => 'webinar artwork',
		'thumbnail'     => 'thumbnail artwork',
		'claude'        => 'made with Claude',
		'chatgpt'       => 'made with ChatGPT',
		'dall-e'        => 'AI-generated',
		'dalle'         => 'AI-generated',
		'midjourney'    => 'AI-generated',
		'firefly'       => 'AI-generated',
		'ai-gen'        => 'AI-generated',
		'awards'        => 'Awards Dinner',
		'gala'          => 'Awards Dinner',
		'dinner'        => 'Awards Dinner',
		'honoree'       => 'Awards Dinner',
		'save-the-date' => 'DPF event artwork',
		'savethedate'   => 'DPF event artwork',
		'invitation'    => 'DPF event artwork',
		'program'       => 'DPF event artwork',
		'poster'        => 'DPF artwork',
		'flyer'         => 'DPF artwork',
		'banner'        => 'DPF artwork',
		'slide'         => 'DPF artwork',
		'social-image'  => 'DPF artwork',
		'placeholder'   => 'DPF artwork',
		'logo'          => 'logo',
		'DPF'           => 'DPF in name',
		'deathpenaltyfocus' => 'DPF in name',
		'headshot'      => 'headshot (often supplied by the person)',
		'staff'         => 'staff photo',
		'board'         => 'board photo',
	) );
}

/** Words in a page title that make images used on it "probably ours". */
function bl_img_dpf_page_words() {
	return apply_filters( 'bl_images_dpf_page_words', array( 'Awards', 'Dinner', 'Gala', 'Webinar' ) );
}

/** Why an image looks like DPF's own (empty array = no hint). */
function bl_img_likely_dpf_reasons( $id ) {
	global $wpdb;
	$reasons = array();
	$file    = (string) get_post_meta( $id, '_wp_attached_file', true );
	$hay     = strtolower( basename( $file ) . ' ' . get_the_title( $id ) );
	foreach ( bl_img_dpf_name_patterns() as $frag => $why ) {
		if ( false !== strpos( $hay, strtolower( $frag ) ) ) {
			$reasons[ $why ] = 1;
		}
	}
	$words = bl_img_dpf_page_words();
	$likes = array();
	foreach ( $words as $w ) {
		$likes[] = $wpdb->prepare( 'up.post_title LIKE %s', '%' . $wpdb->esc_like( $w ) . '%' );
	}
	if ( $likes ) {
		$t = $wpdb->get_var( $wpdb->prepare(
			'SELECT up.post_title FROM ' . bl_img_usage_table() . " u JOIN {$wpdb->posts} up ON up.ID = u.object_id AND u.object_type IN ('post','meta') WHERE u.attachment_id = %d AND ( " . implode( ' OR ', $likes ) . ' ) LIMIT 1',
			$id
		) );
		if ( $t ) {
			$reasons[ 'used on “' . html_entity_decode( wp_strip_all_tags( $t ), ENT_QUOTES, 'UTF-8' ) . '”' ] = 1;
		}
		$parent = (int) wp_get_post_parent_id( $id );
		if ( $parent ) {
			$pt = (string) get_the_title( $parent );
			foreach ( $words as $w ) {
				if ( false !== stripos( $pt, $w ) ) {
					$reasons[ 'uploaded to “' . html_entity_decode( wp_strip_all_tags( $pt ), ENT_QUOTES, 'UTF-8' ) . '”' ] = 1;
					break;
				}
			}
		}
	}
	return array_keys( $reasons );
}

/** SQL condition (on posts alias p) matching the same "likely ours" hints. */
function bl_img_likely_dpf_sql() {
	global $wpdb;
	$or = array();
	foreach ( array_keys( bl_img_dpf_name_patterns() ) as $frag ) {
		$like = '%' . $wpdb->esc_like( $frag ) . '%';
		$or[] = $wpdb->prepare( 'p.post_title LIKE %s', $like );
		$or[] = $wpdb->prepare( "EXISTS (SELECT 1 FROM {$wpdb->postmeta} lf WHERE lf.post_id = p.ID AND lf.meta_key = '_wp_attached_file' AND lf.meta_value LIKE %s)", $like );
	}
	$pw = array();
	$pp = array();
	foreach ( bl_img_dpf_page_words() as $w ) {
		$pw[] = $wpdb->prepare( 'lu.post_title LIKE %s', '%' . $wpdb->esc_like( $w ) . '%' );
		$pp[] = $wpdb->prepare( 'lpp.post_title LIKE %s', '%' . $wpdb->esc_like( $w ) . '%' );
	}
	if ( $pw ) {
		$or[] = 'EXISTS (SELECT 1 FROM ' . bl_img_usage_table() . " lx JOIN {$wpdb->posts} lu ON lu.ID = lx.object_id AND lx.object_type IN ('post','meta') WHERE lx.attachment_id = p.ID AND ( " . implode( ' OR ', $pw ) . ' ))';
		$or[] = "EXISTS (SELECT 1 FROM {$wpdb->posts} lpp WHERE lpp.ID = p.post_parent AND ( " . implode( ' OR ', $pp ) . ' ))';
	}
	return '( ' . implode( ' OR ', $or ) . ' )';
}

/** Upload months (YYYY-MM) of images without provenance, newest first, with counts. */
function bl_img_unverified_months() {
	global $wpdb;
	return $wpdb->get_results( "SELECT SUBSTRING(p.post_date, 1, 7) AS m, COUNT(*) AS n FROM {$wpdb->posts} p
		LEFT JOIN {$wpdb->postmeta} lg ON lg.post_id = p.ID AND lg.meta_key = '_bl_img_ledger_id'
		WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE 'image/%' AND lg.meta_id IS NULL
		GROUP BY SUBSTRING(p.post_date, 1, 7) ORDER BY m DESC", ARRAY_A );
}

/**
 * Record DPF ownership for many images at once. Skips any image that already has
 * provenance (never overwrites a record). Captions are only written when empty
 * and only if asked — existing captions can be on display around the site.
 *
 * $opts: creator, holder, people, note, agreed (bool), write_captions (bool), batch
 */
function bl_img_mark_dpf_owned( $ids, $opts ) {
	$ids = array_slice( array_values( array_unique( array_filter( array_map( 'intval', (array) $ids ) ) ) ), 0, 25 );
	if ( empty( $opts['agreed'] ) ) {
		return new WP_Error( 'attest', 'Please confirm the statement first.', array( 'status' => 400 ) );
	}
	$creator = trim( sanitize_text_field( isset( $opts['creator'] ) ? $opts['creator'] : '' ) );
	if ( '' === $creator ) {
		return new WP_Error( 'creator', 'Enter who made these images (for example “Death Penalty Focus staff”).', array( 'status' => 400 ) );
	}
	$people = isset( $opts['people'] ) && in_array( $opts['people'], array( 'none', 'released', 'event', 'editorial', 'unknown' ), true ) ? $opts['people'] : '';
	$batch  = preg_replace( '/[^a-z0-9\-]/', '', strtolower( isset( $opts['batch'] ) ? (string) $opts['batch'] : '' ) );
	$note   = sanitize_textarea_field( isset( $opts['note'] ) ? $opts['note'] : '' );
	$out    = array();
	foreach ( $ids as $id ) {
		if ( ! bl_img_is_image_attachment( $id ) ) {
			$out[] = array( 'id' => $id, 'status' => 'skip', 'why' => 'Not an image.' );
			continue;
		}
		if ( get_post_meta( $id, '_bl_img_ledger_id', true ) ) {
			$out[] = array( 'id' => $id, 'status' => 'skip', 'why' => 'Already has provenance.' );
			continue;
		}
		$write = ! empty( $opts['write_captions'] ) && '' === trim( (string) get_post_field( 'post_excerpt', $id ) );
		$res   = bl_img_attest_existing( $id, array(
			'basis'           => 'own',
			'creator'         => $creator,
			'holder'          => sanitize_text_field( isset( $opts['holder'] ) ? $opts['holder'] : '' ),
			'permission_note' => trim( 'Bulk ownership batch ' . $batch . ( $note ? ' — ' . $note : '' ) ),
			'people'          => $people,
			'agreed'          => true,
		), $write );
		if ( is_wp_error( $res ) ) {
			$out[] = array( 'id' => $id, 'status' => 'error', 'why' => $res->get_error_message() );
			continue;
		}
		update_post_meta( $id, '_bl_img_match_status', 'dpf_marked' );
		$out[] = array( 'id' => $id, 'status' => 'marked' );
	}
	$marked = wp_list_pluck( array_filter( $out, function ( $r ) { return 'marked' === $r['status']; } ), 'id' );
	if ( $marked ) {
		bl_img_ledger_append( 'attest_batch', array( 'batch' => $batch, 'basis' => 'own', 'creator' => $creator, 'people' => $people, 'note' => $note, 'images' => array_values( $marked ) ) );
	}
	return array( 'results' => $out );
}
