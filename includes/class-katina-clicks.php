<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class KATINA_Clicks {

    const SWEEP_LINKS  = 3;
    const SWEEP_WINDOW = 300;
    const BURST_WINDOW = 300;

    public static function record( KATINA_Link $link, $click_id = '', $page = '' ) {
        $user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
        $is_bot     = KATINA_Bot_Detector::is_bot( $user_agent );
        $referrer   = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';

        // Strip query string from stored referrer — they routinely leak PII
        // (search queries, session tokens, email addresses).
        if ( $referrer ) {
            $parts    = wp_parse_url( $referrer );
            $referrer = ( isset( $parts['scheme'], $parts['host'] ) ? $parts['scheme'] . '://' . $parts['host'] : '' )
                      . ( isset( $parts['path'] ) ? $parts['path'] : '' );
        }

        // The page slug content links carry; without one, the path of a referrer on this site.
        $source_page = $page;
        if ( '' === $source_page && $referrer && wp_parse_url( $referrer, PHP_URL_HOST ) === wp_parse_url( home_url(), PHP_URL_HOST ) ) {
            $source_page = (string) wp_parse_url( $referrer, PHP_URL_PATH );
        }

        if ( strlen( $referrer ) > 2048 ) {
            $referrer = substr( $referrer, 0, 2048 );
        }

        $ua_hash      = $user_agent ? md5( $user_agent ) : '';
        $country_code = self::detect_country();

        $visitor_hash = self::visitor_hash( $user_agent );

        KATINA_Clicks_DB::insert( array(
            'link_id'         => $link->get_id(),
            'clicked_at'      => current_time( 'mysql', true ),
            'referrer'        => $referrer,
            'country_code'    => $country_code,
            'user_agent_hash' => $ua_hash,
            'visitor_hash'    => $visitor_hash,
            'is_bot'          => $is_bot ? 1 : 0,
            'click_id'        => $click_id,
            'source_page'     => substr( $source_page, 0, 200 ),
        ) );

        if ( '' !== $visitor_hash ) {
            KATINA_Clicks_DB::flag_sweep( $visitor_hash, gmdate( 'Y-m-d H:i:s', time() - self::SWEEP_WINDOW ), self::SWEEP_LINKS );
        }

        KATINA_Clicks_DB::flag_bursts( $link->get_id(), $ua_hash, gmdate( 'Y-m-d H:i:s', time() - self::BURST_WINDOW ), self::burst_thresholds() );
    }

    /**
     * Burst rules, per BURST_WINDOW: a user agent seen as agent_visitors or more
     * visitors from agent_countries or more countries (or from as many pages as
     * visitors), or one link clicked from link_countries or more countries.
     * The visitor and country counts rise with the site's normal click rate, so
     * a busy site needs a bigger burst. The katina_burst_thresholds filter can
     * change them; 0 turns a rule (or the country part of the agent rule) off.
     */
    public static function burst_thresholds() {
        $floor    = max( 5, (int) ceil( self::clicks_per_window() ) );
        $defaults = array(
            'agent_visitors'  => $floor,
            'agent_countries' => 3,
            'link_countries'  => $floor,
        );

        return array_map( 'intval', wp_parse_args( (array) apply_filters( 'katina_burst_thresholds', $defaults ), $defaults ) );
    }

    // Average clicks per BURST_WINDOW over the last 7 days, cached for an hour.
    private static function clicks_per_window() {
        $rate = get_transient( 'katina_clicks_per_window' );
        if ( false === $rate ) {
            global $wpdb;
            $table = KATINA_Clicks_DB::get_table_name();
            $week  = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM {$table} WHERE clicked_at >= %s",
                gmdate( 'Y-m-d H:i:s', time() - WEEK_IN_SECONDS )
            ) );
            $rate = $week * self::BURST_WINDOW / WEEK_IN_SECONDS;
            set_transient( 'katina_clicks_per_window', $rate, HOUR_IN_SECONDS );
        }

        return (float) $rate;
    }

    // One-way hash of IP + UA under a salt that changes daily, so it can group one visitor's clicks within a day and nothing longer. The IP is hashed here and never stored, whatever the IP collection setting says.
    private static function visitor_hash( $user_agent ) {
        $ip = self::get_client_ip();
        if ( '' === $ip && '' === $user_agent ) {
            return '';
        }

        return substr( hash_hmac( 'sha256', $ip . '|' . $user_agent, wp_salt( 'auth' ) . gmdate( 'Y-m-d' ) ), 0, 16 );
    }

    public static function detect_country() {
        // A CDN-supplied country code carries no IP, so it's read even when IP collection is off.
        foreach ( array( 'HTTP_CF_IPCOUNTRY', 'HTTP_GEOIP_COUNTRY_CODE', 'HTTP_CLOUDFRONT_VIEWER_COUNTRY' ) as $header ) {
            if ( empty( $_SERVER[ $header ] ) ) {
                continue;
            }
            $code = strtoupper( sanitize_text_field( wp_unslash( $_SERVER[ $header ] ) ) );
            if ( preg_match( '/^[A-Z]{2}$/', $code ) && ! in_array( $code, array( 'XX', 'T1' ), true ) ) {
                return $code;
            }
        }

        // Honor the GDPR toggle: when IP collection is disabled, skip every
        // header read so no IP is touched, looked up, or potentially logged.
        if ( get_option( 'katina_disable_ip_collection', 'yes' ) === 'yes' ) {
            return '';
        }

        $ip = self::get_client_ip();
        if ( ! $ip ) {
            return '';
        }

        if ( function_exists( 'geoip_country_code_by_name' ) ) {
            $code = @geoip_country_code_by_name( $ip );
            return $code ? $code : '';
        }

        return '';
    }

    private static function get_client_ip() {
        $headers = array(
            'HTTP_CF_CONNECTING_IP',
            'HTTP_X_FORWARDED_FOR',
            'HTTP_X_REAL_IP',
            'REMOTE_ADDR',
        );

        foreach ( $headers as $header ) {
            if ( ! empty( $_SERVER[ $header ] ) ) {
                $ip = sanitize_text_field( wp_unslash( $_SERVER[ $header ] ) );
                if ( strpos( $ip, ',' ) !== false ) {
                    $ip = trim( explode( ',', $ip )[0] );
                }
                if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
                    return $ip;
                }
            }
        }

        if ( isset( $_SERVER['REMOTE_ADDR'] ) ) {
            $ip = filter_var( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ), FILTER_VALIDATE_IP );
            return $ip ? $ip : '';
        }

        return '';
    }
}
