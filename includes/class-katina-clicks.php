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
        // Each header counts only when the proxy that sets it passed the request on.
        $sources = array( 'HTTP_CF_IPCOUNTRY' => self::via_cloudflare() );
        if ( ! $sources['HTTP_CF_IPCOUNTRY'] && self::is_trusted_proxy( self::remote_addr() ) ) {
            $sources['HTTP_GEOIP_COUNTRY_CODE']        = true;
            $sources['HTTP_CLOUDFRONT_VIEWER_COUNTRY'] = true;
        }
        foreach ( array_keys( array_filter( $sources ) ) as $header ) {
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

    // REMOTE_ADDR, or the address a proxy in front of the site reports. Forwarding
    // headers are read only when REMOTE_ADDR is a trusted proxy, so a visitor can't set them.
    private static function get_client_ip() {
        $remote = self::remote_addr();
        $ip     = $remote;

        if ( '' !== $remote && self::is_cloudflare( $remote ) ) {
            $ip = self::header_ip( 'HTTP_CF_CONNECTING_IP' );
            $ip = '' !== $ip ? $ip : $remote;
        } elseif ( '' !== $remote && self::is_trusted_proxy( $remote ) ) {
            $hop = '';
            // The proxy appends the address it saw, so read from the right and skip other proxies.
            foreach ( array_reverse( self::forwarded_hops() ) as $entry ) {
                if ( ! self::is_trusted_proxy( $entry ) ) {
                    $hop = $entry;
                    break;
                }
            }
            $real = self::header_ip( 'HTTP_X_REAL_IP' );
            if ( '' !== $real && self::is_trusted_proxy( $real ) ) {
                $real = '';
            }
            // A proxy that sets one header passes the other through from the visitor, so when they disagree neither is reliable.
            if ( '' !== $hop && '' !== $real && $hop !== $real ) {
                $hop = '';
            } elseif ( '' === $hop ) {
                $hop = $real;
            }
            if ( '' !== $hop ) {
                $ip = $hop;
            }
        }

        return (string) apply_filters( 'katina_client_ip', $ip );
    }

    // True when Cloudflare passed the request on: REMOTE_ADDR is a Cloudflare edge, the
    // host restored the visitor's address from Cloudflare's header, or a local proxy
    // received the request from Cloudflare.
    private static function via_cloudflare() {
        $remote = self::remote_addr();
        if ( '' === $remote ) {
            return false;
        }
        if ( self::is_cloudflare( $remote ) || ( ! self::is_trusted_proxy( $remote ) && self::header_ip( 'HTTP_CF_CONNECTING_IP' ) === $remote ) ) {
            return true;
        }
        $hops = self::forwarded_hops();

        return self::is_trusted_proxy( $remote ) && $hops && self::is_cloudflare( end( $hops ) );
    }

    private static function remote_addr() {
        return isset( $_SERVER['REMOTE_ADDR'] ) ? self::normalize_ip( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) ) : '';
    }

    private static function forwarded_hops() {
        if ( empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
            return array();
        }
        $hops = array_map( array( __CLASS__, 'normalize_ip' ), explode( ',', sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) ) );

        return array_values( array_filter( $hops ) );
    }

    private static function header_ip( $header ) {
        return empty( $_SERVER[ $header ] ) ? '' : self::normalize_ip( sanitize_text_field( wp_unslash( $_SERVER[ $header ] ) ) );
    }

    // A valid IP in canonical form, with IPv4-mapped IPv6 (::ffff:1.2.3.4) as plain IPv4, or ''.
    private static function normalize_ip( $ip ) {
        $bin = @inet_pton( trim( (string) $ip ) );
        if ( false === $bin ) {
            return '';
        }
        if ( 16 === strlen( $bin ) && 0 === strncmp( $bin, str_repeat( "\0", 10 ) . "\xff\xff", 12 ) ) {
            $bin = substr( $bin, 12 );
        }

        return (string) inet_ntop( $bin );
    }

    // Private and reserved addresses (a proxy on the same host or network), Cloudflare's
    // edges, and any range added through the katina_trusted_proxies filter.
    private static function is_trusted_proxy( $ip ) {
        if ( '' === $ip ) {
            return false;
        }
        if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) || self::is_cloudflare( $ip ) ) {
            return true;
        }

        return self::in_ranges( $ip, (array) apply_filters( 'katina_trusted_proxies', array() ) );
    }

    // Cloudflare's published edge ranges (cloudflare.com/ips).
    private static function is_cloudflare( $ip ) {
        return self::in_ranges( $ip, array(
            '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
            '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
            '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
            '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
            '2a06:98c0::/29', '2c0f:f248::/32',
        ) );
    }

    private static function in_ranges( $ip, array $ranges ) {
        $addr = @inet_pton( $ip );
        if ( false === $addr ) {
            return false;
        }

        foreach ( $ranges as $range ) {
            $range = (string) $range;
            list( $net, $bits ) = false !== strpos( $range, '/' ) ? explode( '/', $range, 2 ) : array( $range, '' );
            $net = @inet_pton( $net );
            if ( false === $net || strlen( $net ) !== strlen( $addr ) ) {
                continue;
            }
            $bits = '' === $bits ? 8 * strlen( $net ) : (int) $bits;
            if ( $bits < 0 || $bits > 8 * strlen( $net ) ) {
                continue;
            }
            $bytes = intdiv( (int) $bits, 8 );
            $rest  = (int) $bits % 8;
            if ( 0 !== strncmp( $addr, $net, $bytes ) ) {
                continue;
            }
            if ( 0 === $rest ) {
                return true;
            }
            $mask = chr( ( 0xff << ( 8 - $rest ) ) & 0xff );
            if ( ( $addr[ $bytes ] & $mask ) === ( $net[ $bytes ] & $mask ) ) {
                return true;
            }
        }

        return false;
    }
}
