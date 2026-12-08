<?php

namespace ACore\Hooks\User;

add_action('init', __NAMESPACE__ . '\\acore_create_login_history_table');

function acore_create_login_history_table() {
    if (get_option('acore_login_history_db_version') === '2') {
        return;
    }

    global $wpdb;
    $table   = $wpdb->prefix . 'acore_login_history';
    $collate = $wpdb->get_charset_collate();
    $sql = "CREATE TABLE $table (
        id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        user_id bigint(20) UNSIGNED NOT NULL,
        ip_address varchar(45) NOT NULL,
        country varchar(10) NOT NULL DEFAULT 'Unknown',
        source varchar(20) NOT NULL DEFAULT 'website',
        login_at datetime NOT NULL,
        PRIMARY KEY (id),
        KEY user_id (user_id),
        KEY login_at (login_at)
    ) $collate;";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);
    update_option('acore_login_history_db_version', '2');
}

add_action('wp_login', __NAMESPACE__ . '\\acore_log_login', 10, 2);

function acore_log_login($user_login, $user) {
    if (get_option('acore_security_logging', '0') !== '1') {
        return;
    }

    global $wpdb;

    $ip = acore_resolve_client_ip();
    $country = acore_lookup_country($ip);

    $wpdb->insert(
        $wpdb->prefix . 'acore_login_history',
        [
            'user_id'    => $user->ID,
            'ip_address' => $ip,
            'country'    => $country,
            'source'     => 'website',
            'login_at'   => current_time('mysql'),
        ],
        ['%d', '%s', '%s', '%s', '%s']
    );

    // Also capture the account's most recent in-game login IP.
    acore_log_ingame_last_ip($user);
}

/**
 * Record the player's last in-game login IP (from the game account table) as an
 * "ingame" connection entry. Skipped if it already matches the latest one.
 */
function acore_log_ingame_last_ip($user) {
    try {
        $conn = \ACore\Manager\ACoreServices::I()->getAccountEm()->getConnection();
        $row  = $conn->executeQuery(
            'SELECT last_ip, last_login FROM account WHERE username = ?',
            [strtoupper($user->user_login)]
        )->fetchAssociative();
    } catch (\Throwable $e) {
        return;
    }

    if (!$row || empty($row['last_ip']) || $row['last_ip'] === '0.0.0.0') {
        return;
    }

    $ip      = sanitize_text_field($row['last_ip']);
    $loginAt = !empty($row['last_login']) ? $row['last_login'] : current_time('mysql');

    global $wpdb;
    $table = $wpdb->prefix . 'acore_login_history';

    // De-dup: skip if the latest ingame row already matches this IP + time.
    $last = $wpdb->get_row($wpdb->prepare(
        "SELECT ip_address, login_at FROM {$table} WHERE user_id = %d AND source = 'ingame' ORDER BY login_at DESC, id DESC LIMIT 1",
        $user->ID
    ), ARRAY_A);
    if ($last && $last['ip_address'] === $ip && (string) $last['login_at'] === (string) $loginAt) {
        return;
    }

    $wpdb->insert(
        $table,
        [
            'user_id'    => $user->ID,
            'ip_address' => $ip,
            'country'    => acore_lookup_country($ip),
            'source'     => 'ingame',
            'login_at'   => $loginAt,
        ],
        ['%d', '%s', '%s', '%s', '%s']
    );
}

function acore_resolve_client_ip() {
    $remote = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    $ip     = $remote;

    // Honour forwarded headers only when REMOTE_ADDR is a configured trusted proxy.
    if (get_option('acore_trust_proxy_headers', '0') === '1' && acore_ip_is_trusted_proxy($remote)) {
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $parts     = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
            $candidate = trim($parts[0]);
            if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                $ip = $candidate;
            }
        } elseif (!empty($_SERVER['HTTP_CLIENT_IP']) && filter_var($_SERVER['HTTP_CLIENT_IP'], FILTER_VALIDATE_IP)) {
            $ip = $_SERVER['HTTP_CLIENT_IP'];
        }
    }

    $ip = trim((string) $ip);
    if (!filter_var($ip, FILTER_VALIDATE_IP)) {
        $ip = $remote;
    }
    return $ip;
}

function acore_ip_is_trusted_proxy($ip): bool {
    $list = get_option('acore_trusted_proxies', '');
    if (!is_string($list) || trim($list) === '') {
        return false;
    }
    foreach (preg_split('/[\s,]+/', trim($list)) as $entry) {
        if ($entry !== '' && acore_ip_in_cidr($ip, $entry)) {
            return true;
        }
    }
    return false;
}

function acore_ip_in_cidr($ip, $cidr): bool {
    if (strpos($cidr, '/') === false) {
        return $ip === $cidr;
    }
    list($subnet, $bits) = explode('/', $cidr, 2);
    if (!ctype_digit((string) $bits)) {
        return false;
    }
    $bits  = (int) $bits;
    $ipBin = @inet_pton($ip);
    $suBin = @inet_pton($subnet);
    if ($ipBin === false || $suBin === false || strlen($ipBin) !== strlen($suBin)) {
        return false;
    }
    if ($bits > strlen($ipBin) * 8) {
        return false;
    }
    $bytes = intdiv($bits, 8);
    $rem   = $bits % 8;
    if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($suBin, 0, $bytes)) {
        return false;
    }
    if ($rem > 0) {
        $mask = chr((0xff << (8 - $rem)) & 0xff);
        if ((ord($ipBin[$bytes]) & ord($mask)) !== (ord($suBin[$bytes]) & ord($mask))) {
            return false;
        }
    }
    return true;
}

function acore_geoip_is_public_ip($ip): bool {
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        return false;
    }
    $long = ip2long($ip);
    // RFC 6598 shared address space (100.64.0.0/10) is not covered by the flags.
    if ($long !== false && ($long & 0xFFC00000) === (ip2long('100.64.0.0') & 0xFFC00000)) {
        return false;
    }
    return true;
}

// Reuse a country already resolved for this IP in the history table (oldest wins).
function acore_geoip_known_country($ip) {
    global $wpdb;
    $table = $wpdb->prefix . 'acore_login_history';
    $c = $wpdb->get_var($wpdb->prepare(
        "SELECT country FROM {$table} WHERE ip_address = %s AND country NOT IN ('Unknown', 'Local', '') ORDER BY login_at ASC, id ASC LIMIT 1",
        $ip
    ));
    return $c ?: null;
}

// Each provider has its own cooldown, so switching provider is not held up by the other's.
function acore_geoip_blocked_key(): string {
    switch (acore_geoip_provider()) {
        case 'internetdata':
            return 'acore_geoip_blocked_internetdata';
        case 'ip2location':
            return 'acore_geoip_blocked_ip2location';
        default:
            return 'acore_geoip_blocked';
    }
}

function acore_geoip_is_blocked(): bool {
    return (bool) get_transient(acore_geoip_blocked_key());
}

// Honour ip-api rate-limit headers: if X-Rl hits 0, stop calling for X-Ttl seconds.
function acore_geoip_note_headers($response): void {
    $rl  = wp_remote_retrieve_header($response, 'x-rl');
    $ttl = wp_remote_retrieve_header($response, 'x-ttl');
    if ($rl !== '' && (int) $rl <= 0) {
        set_transient('acore_geoip_blocked', 1, max(1, (int) $ttl));
    }
}

// "ip-api" unless the setting names InternetData or IP2Location.io.
function acore_geoip_provider(): string {
    $provider = get_option('acore_geoip_provider', 'ip-api');
    return in_array($provider, ['internetdata', 'ip2location'], true) ? $provider : 'ip-api';
}

// InternetData answers a burst with 429 and Retry-After; a key's used-up quota is a 429 without
// one, so lookups pause until the next UTC day and try again.
function acore_geoip_internetdata_note_limit($response): void {
    if ((int) wp_remote_retrieve_response_code($response) !== 429) {
        return;
    }
    $retry = (int) wp_remote_retrieve_header($response, 'retry-after');
    set_transient(
        'acore_geoip_blocked_internetdata',
        1,
        $retry > 0 ? $retry : DAY_IN_SECONDS - (time() % DAY_IN_SECONDS)
    );
}

// One InternetData lookup. Returns the ISO country code, 'Local' for an address it calls a bogon
// that the public-IP check lets through (a documentation range, a 6to4 address whose embedded
// IPv4 is private or reserved, or a Teredo address whose server IPv4 is), '' when it answered
// with no country, or null when the request failed (error, rate limit, any other status, or an
// answer without a location).
function acore_geoip_internetdata_country($ip): ?string {
    $headers = ['Accept' => 'application/json'];
    // The key is optional: without one the API still answers the country.
    $key = trim((string) get_option('acore_internetdata_api_key', ''));
    if ($key !== '') {
        $headers['Authorization'] = 'Bearer ' . $key;
    }

    $response = wp_remote_get('https://api.internetdata.io/' . rawurlencode($ip), [
        'timeout' => 3,
        'headers' => $headers,
    ]);
    if (is_wp_error($response)) {
        return null;
    }
    acore_geoip_internetdata_note_limit($response);
    if ((int) wp_remote_retrieve_response_code($response) !== 200) {
        return null;
    }

    $data = json_decode(wp_remote_retrieve_body($response), true);
    if (!is_array($data['location'] ?? null)) {
        return null;
    }
    if (($data['is_bogon'] ?? false) === true) {
        return 'Local';
    }
    $country = $data['location']['country'] ?? null;
    if (is_string($country) && preg_match('/^[A-Za-z]{2}$/', $country)) {
        return strtoupper($country);
    }
    return '';
}

// IP2Location.io answers 429 once the daily (no key) or monthly (key) quota is used up, so
// lookups pause until the next UTC day and try again.
function acore_geoip_ip2location_note_limit($response): void {
    if ((int) wp_remote_retrieve_response_code($response) !== 429) {
        return;
    }
    set_transient('acore_geoip_blocked_ip2location', 1, DAY_IN_SECONDS - (time() % DAY_IN_SECONDS));
}

// One IP2Location.io lookup. Returns the ISO country code, '' when it answered with no country
// (reserved and documentation ranges come back with null fields), or null when the request
// failed (error, invalid key, rate limit or any other status).
function acore_geoip_ip2location_country($ip): ?string {
    $headers = ['Accept' => 'application/json'];
    // The key is optional: without one the API allows 1,000 lookups a day.
    $key = trim((string) get_option('acore_ip2location_api_key', ''));
    if ($key !== '') {
        $headers['Authorization'] = 'Bearer ' . $key;
    }

    $response = wp_remote_get('https://api.ip2location.io/?ip=' . rawurlencode($ip), [
        'timeout' => 3,
        'headers' => $headers,
    ]);
    if (is_wp_error($response)) {
        return null;
    }
    acore_geoip_ip2location_note_limit($response);
    if ((int) wp_remote_retrieve_response_code($response) !== 200) {
        return null;
    }

    $data = json_decode(wp_remote_retrieve_body($response), true);
    if (!is_array($data) || isset($data['error'])) {
        return null;
    }
    $country = $data['country_code'] ?? null;
    if (is_string($country) && preg_match('/^[A-Za-z]{2}$/', $country)) {
        return strtoupper($country);
    }
    return '';
}

function acore_lookup_country($ip) {
    if (!acore_geoip_is_public_ip($ip)) {
        return 'Local';
    }
    if (get_option('acore_geoip_lookup', '0') !== '1') {
        return 'Unknown';
    }
    // Already resolved this IP before? Reuse it - no API call.
    $known = acore_geoip_known_country($ip);
    if ($known) {
        return $known;
    }
    // Inside a provider cooldown - defer to the backfill cron.
    if (acore_geoip_is_blocked()) {
        return 'Unknown';
    }

    if (acore_geoip_provider() === 'internetdata') {
        // '' (answered, no country) is stored as is; only a failed request is left for the backfill.
        return acore_geoip_internetdata_country($ip) ?? 'Unknown';
    }
    if (acore_geoip_provider() === 'ip2location') {
        return acore_geoip_ip2location_country($ip) ?? 'Unknown';
    }

    $response = wp_remote_get("http://ip-api.com/json/{$ip}?fields=status,countryCode", [
        'timeout' => 3,
    ]);
    if (is_wp_error($response)) {
        return 'Unknown';
    }
    acore_geoip_note_headers($response);

    $data = json_decode(wp_remote_retrieve_body($response), true);
    if (isset($data['status'], $data['countryCode']) && $data['status'] === 'success') {
        return $data['countryCode'];
    }
    return 'Unknown';
}

/* GeoIP backfill: resolve Unknown countries in the background, oldest first,
   reusing known IPs and using the batch endpoint, within ip-api's limits.
   InternetData's batch endpoint needs a paid plan, so it looks the same IPs up one by one,
   and so does IP2Location.io, which has no batch endpoint. */
add_filter('cron_schedules', function ($s) {
    if (!isset($s['acore_5min'])) {
        $s['acore_5min'] = ['interval' => 300, 'display' => 'Every 5 minutes (ACore)'];
    }
    return $s;
});

add_action('init', __NAMESPACE__ . '\\acore_geoip_schedule_backfill');
function acore_geoip_schedule_backfill() {
    if (!wp_next_scheduled('acore_geoip_backfill_event')) {
        wp_schedule_event(time() + 300, 'acore_5min', 'acore_geoip_backfill_event');
    }
}

add_action('acore_geoip_backfill_event', __NAMESPACE__ . '\\acore_geoip_backfill');
function acore_geoip_backfill() {
    if (get_option('acore_security_logging', '0') !== '1'
        || get_option('acore_geoip_lookup', '0') !== '1'
        || acore_geoip_is_blocked()) {
        return;
    }

    global $wpdb;
    $table = $wpdb->prefix . 'acore_login_history';

    $rows = $wpdb->get_results(
        "SELECT ip_address, MIN(login_at) AS oldest
         FROM {$table}
         WHERE country = 'Unknown'
         GROUP BY ip_address
         ORDER BY oldest ASC
         LIMIT 100",
        ARRAY_A
    );
    if (!$rows) {
        return;
    }

    $toQuery = [];
    foreach ($rows as $r) {
        $ip = $r['ip_address'];
        if (!acore_geoip_is_public_ip($ip)) {
            $wpdb->query($wpdb->prepare("UPDATE {$table} SET country = 'Local' WHERE ip_address = %s AND country = 'Unknown'", $ip));
            continue;
        }
        $known = acore_geoip_known_country($ip);
        if ($known) {
            $wpdb->query($wpdb->prepare("UPDATE {$table} SET country = %s WHERE ip_address = %s AND country = 'Unknown'", $known, $ip));
            continue;
        }
        $toQuery[] = $ip;
    }
    if (empty($toQuery)) {
        return;
    }

    $toQuery = array_slice(array_values(array_unique($toQuery)), 0, 100);
    if (acore_geoip_provider() === 'internetdata') {
        acore_geoip_backfill_internetdata($table, $toQuery);
        return;
    }
    if (acore_geoip_provider() === 'ip2location') {
        acore_geoip_backfill_ip2location($table, $toQuery);
        return;
    }

    $response = wp_remote_post('http://ip-api.com/batch?fields=status,countryCode,query', [
        'timeout' => 5,
        'headers' => ['Content-Type' => 'application/json'],
        'body'    => wp_json_encode(array_map(function ($ip) { return ['query' => $ip]; }, $toQuery)),
    ]);
    if (is_wp_error($response)) {
        return;
    }
    acore_geoip_note_headers($response);

    $results = json_decode(wp_remote_retrieve_body($response), true);
    if (!is_array($results)) {
        return;
    }
    foreach ($results as $res) {
        if (empty($res['query'])) {
            continue;
        }
        if (isset($res['status'], $res['countryCode']) && $res['status'] === 'success') {
            $wpdb->query($wpdb->prepare(
                "UPDATE {$table} SET country = %s WHERE ip_address = %s AND country = 'Unknown'",
                $res['countryCode'],
                $res['query']
            ));
        }
    }
}

function acore_geoip_backfill_internetdata($table, array $ips): void {
    global $wpdb;
    foreach ($ips as $ip) {
        $country = acore_geoip_internetdata_country($ip);
        if ($country === null) {
            // Failed or rate limited: leave the rest for the next run.
            return;
        }
        // An answer with no country is stored as '', which the views show as Unknown, so the
        // address leaves the backfill queue rather than being looked up again every run.
        $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET country = %s WHERE ip_address = %s AND country = 'Unknown'",
            $country,
            $ip
        ));
    }
}

function acore_geoip_backfill_ip2location($table, array $ips): void {
    global $wpdb;
    foreach ($ips as $ip) {
        $country = acore_geoip_ip2location_country($ip);
        if ($country === null) {
            // Failed or rate limited: leave the rest for the next run.
            return;
        }
        $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET country = %s WHERE ip_address = %s AND country = 'Unknown'",
            $country,
            $ip
        ));
    }
}

function acore_get_login_history($user_id, $limit = 50) {
    global $wpdb;
    $table = $wpdb->prefix . 'acore_login_history';
    return $wpdb->get_results($wpdb->prepare(
        "SELECT ip_address, country, login_at, source FROM $table WHERE user_id = %d ORDER BY login_at DESC LIMIT %d",
        $user_id,
        $limit
    ), ARRAY_A);
}

function acore_format_connection_date($datetime_str) {
    $dt = new \DateTime($datetime_str);
    $day = (int) $dt->format('j');

    if (in_array($day % 100, [11, 12, 13])) {
        $suffix = 'th';
    } else {
        switch ($day % 10) {
            case 1:  $suffix = 'st'; break;
            case 2:  $suffix = 'nd'; break;
            case 3:  $suffix = 'rd'; break;
            default: $suffix = 'th';
        }
    }

    return sprintf('%d%s of %s, %s at %s',
        $day,
        $suffix,
        $dt->format('F'),
        $dt->format('Y'),
        $dt->format('H:i')
    );
}
