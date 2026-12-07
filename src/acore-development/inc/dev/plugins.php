<?php
/**
 * The plugins the CMS needs (the ones the ACore plugin lists as required): installed from wordpress.org when
 * missing and activated - for the whole network on multisite.
 *
 * Happens when switching to this theme, on an administrator's page load until the test shop setup has completed and
 * then while a plugin it couldn't download is still missing (setup.php), and with wp acore-dev setup, which Docker
 * runs at start. No user input is involved: the list below, from
 * wordpress.org only. A failed download is retried at most every 10 minutes; administrators see the reason on the
 * ACore Development page.
 */

defined('ABSPATH') || exit;

/** slug => [name, main file]. Filter: acore_theme_required_plugins. */
function acore_theme_required_plugins()
{
    return apply_filters('acore_theme_required_plugins', [
        'woocommerce' => ['WooCommerce', 'woocommerce/woocommerce.php'],
        'mycred'      => ['myCred', 'mycred/mycred.php'],
        'wp-2fa'      => ['WP 2FA', 'wp-2fa/wp-2fa.php'],
    ]);
}

/**
 * Pinned releases for older WordPress versions: slug => [ WordPress below this version => release to install ].
 * The latest release is installed when WordPress is new enough.
 *
 * WordPress 6.8.x gets the versions the live ChromieCraft site runs (WordPress 6.8): WooCommerce 10.1.4 (needs
 * WordPress 6.7+), myCred 2.9.4.5, WP 2FA 2.9.3. WordPress 6.9.x gets WooCommerce 11.0.1 (11.1+ needs WordPress 7.0).
 * Filter: acore_theme_plugin_fallbacks.
 */
function acore_theme_plugin_fallbacks()
{
    return apply_filters('acore_theme_plugin_fallbacks', [
        'woocommerce' => [
            '6.9' => '10.1.4',   // WordPress 6.8.x, as on live
            '7.0' => '11.0.1',   // WordPress 6.9.x
        ],
        'mycred'      => [
            '6.9' => '2.9.4.5',  // WordPress 6.8.x, as on live
        ],
        'wp-2fa'      => [
            '6.9' => '2.9.3',    // WordPress 6.8.x, as on live
        ],
    ]);
}

/** The release to install for this WordPress: a pinned version, or "latest". */
function acore_theme_plugin_version_for_wordpress($slug)
{
    $fallbacks = acore_theme_plugin_fallbacks();
    if (empty($fallbacks[$slug])) {
        return 'latest';
    }
    $wp = get_bloginfo('version');
    $below = $fallbacks[$slug];
    uksort($below, 'version_compare');
    foreach ($below as $wpBelow => $release) {
        if (version_compare($wp, $wpBelow, '<')) {
            return $release;
        }
    }
    return 'latest';
}

function acore_theme_load_plugin_admin()
{
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
}

/**
 * The wp-admin media functions some plugins call when they're activated: myCred 4.0.5 uploads its default point image
 * with wp_generate_attachment_metadata(). wp-admin and WP-CLI load it only after init, and the after_switch_theme and
 * administrator setup hooks activate plugins on init, so without these includes activating myCred there is a fatal
 * error, in a web request or a WP-CLI run alike.
 */
function acore_theme_load_activation_admin()
{
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';
}

/** installed | active | missing, for a required plugin's main file. */
function acore_theme_plugin_state($file)
{
    acore_theme_load_plugin_admin();
    if (is_plugin_active($file) || (is_multisite() && is_plugin_active_for_network($file))) {
        return 'active';
    }
    return array_key_exists($file, get_plugins()) ? 'installed' : 'missing';
}

/** Downloads a plugin from wordpress.org. True when it is installed afterwards. */
function acore_theme_install_plugin($slug, $file, &$log)
{
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/misc.php';
    require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

    if (!(defined('WP_CLI') && WP_CLI) && get_transient('acore_theme_install_wait_' . $slug)) {
        return false;   // failed a few minutes ago: don't slow every page load down (WP-CLI always tries)
    }
    set_transient('acore_theme_install_wait_' . $slug, 1, 10 * MINUTE_IN_SECONDS);

    if (function_exists('set_time_limit')) {
        @set_time_limit(300);   // a plugin download can take longer than PHP's default 30 seconds
    }

    if (get_filesystem_method() !== 'direct') {
        $message = 'WordPress can\'t write to wp-content/plugins (file permissions)';
    } else {
        // the latest release, or the pinned one for an older WordPress (acore_theme_plugin_fallbacks)
        $version  = acore_theme_plugin_version_for_wordpress($slug);
        $package  = 'https://downloads.wordpress.org/plugin/' . rawurlencode($slug)
            . ($version === 'latest' ? '.latest-stable.zip' : '.' . rawurlencode($version) . '.zip');
        $skin     = new Automatic_Upgrader_Skin();
        $upgrader = new Plugin_Upgrader($skin);
        $result   = $upgrader->install($package);
        if (!is_wp_error($result) && $result) {
            wp_clean_plugins_cache();
            delete_transient('acore_theme_install_wait_' . $slug);
            acore_theme_plugin_error($slug, null);
            $log[] = "Plugin installed: $slug" . ($version === 'latest' ? '' : " $version (pinned for WordPress " . get_bloginfo('version') . ')');
            return array_key_exists($file, get_plugins());
        }
        $message = is_wp_error($result) ? $result->get_error_message() : implode(' ', array_map('wp_strip_all_tags', (array) $skin->get_upgrade_messages()));
    }
    acore_theme_plugin_error($slug, $message ?: 'download failed');
    $log[] = "Plugin $slug could not be installed: " . ($message ?: 'download failed');
    return false;
}

/** Remembers (or clears, with null) why a plugin couldn't be installed, for the info page. */
function acore_theme_plugin_error($slug, $message = false)
{
    $errors = get_option('acore_theme_plugin_errors', []);
    $errors = is_array($errors) ? $errors : [];
    if ($message === false) {
        return isset($errors[$slug]) ? $errors[$slug] : '';
    }
    if ($message === null) {
        unset($errors[$slug]);
    } else {
        $errors[$slug] = $message;
    }
    update_option('acore_theme_plugin_errors', $errors, false);
    return '';
}


/**
 * Installs (only when $allowInstall: an administrator or WP-CLI) and activates the required plugins. Returns true when
 * all of them are active now (a plugin activated during this request is only loaded from the next one).
 * $onlyMissing: only the plugins that aren't installed (a plugin an administrator deactivated stays so); then returns
 * true when none was missing.
 */
function acore_theme_ensure_plugins(&$log, $allowInstall, $onlyMissing = false)
{
    $allActive = true;
    foreach (acore_theme_required_plugins() as $slug => $plugin) {
        list($name, $file) = $plugin;
        $state = acore_theme_plugin_state($file);
        if ($state === 'active' || ($onlyMissing && $state !== 'missing')) {
            continue;
        }
        $allActive = false;
        if ($state === 'missing') {
            if (!$allowInstall) {
                $log[] = "$name is not installed (an administrator's visit or wp acore-dev setup installs it).";
                continue;
            }
            if (!acore_theme_install_plugin($slug, $file, $log)) {
                continue;
            }
        }
        acore_theme_load_activation_admin();
        $result = activate_plugin($file, '', is_multisite());
        if (is_wp_error($result)) {
            $log[] = "$name could not be activated: " . $result->get_error_message();
        } else {
            $log[] = "$name activated" . (is_multisite() ? ' for the network' : '') . '.';
        }
    }
    return $allActive;
}

/** WooCommerce ready to use: no setup wizard, no "coming soon" page, accounts needed (the services use the login). */
function acore_theme_woocommerce_defaults(&$log)
{
    $defaults = [
        'woocommerce_coming_soon'                      => 'no',
        'woocommerce_store_pages_only'                 => 'no',
        'woocommerce_task_list_hidden'                 => 'yes',
        'woocommerce_extended_task_list_hidden'        => 'yes',
        'woocommerce_task_list_reminder_bar_hidden'    => 'yes',   // the "x steps left" bar
        'woocommerce_enable_guest_checkout'            => 'no',
        'woocommerce_enable_checkout_login_reminder'   => 'yes',
        'woocommerce_enable_signup_and_login_from_checkout' => 'no',
        'woocommerce_allow_tracking'                   => 'no',
        'woocommerce_show_marketplace_suggestions'     => 'no',
    ];
    foreach ($defaults as $option => $value) {
        if (get_option($option) !== $value) {
            update_option($option, $value);
        }
    }
    $profile = get_option('woocommerce_onboarding_profile', []);
    if (!is_array($profile) || empty($profile['skipped']) && empty($profile['completed'])) {
        update_option('woocommerce_onboarding_profile', array_merge(is_array($profile) ? $profile : [], ['skipped' => true]));
    }
    $log[] = 'WooCommerce settings: setup wizard skipped, store open (no "coming soon"), checkout needs an account.';
}

/** The name of the theme's points (myCred point type) and the WooCommerce currency they become. */
define('ACORE_THEME_POINTS_SINGULAR', 'AzerothCore Point');
define('ACORE_THEME_POINTS_PLURAL', 'AzerothCore Points');

/**
 * Prices and payments in points instead of money, with myCred's own WooCommerce integration:
 *  - the default point type is named "AzerothCore Points" (unless it was renamed already)
 *  - WooCommerce's currency is that point type ("MYC"), shown as "25 AzerothCore Points", no decimals
 *  - myCred's gateway add-on is active and its "pay with points" method enabled
 * Returns false when myCred isn't loaded yet (activated during this request).
 */
function acore_theme_points_defaults(&$log)
{
    if (!function_exists('mycred_get_option') || !function_exists('mycred_update_option')) {
        $log[] = 'myCred is not loaded yet: points are set up on the next page load.';
        return false;
    }

    // the point type's name (myCred's defaults are "Point" / "Points")
    $core = mycred_get_option('mycred_pref_core', []);
    if (is_array($core)) {
        $plural = isset($core['name']['plural']) ? $core['name']['plural'] : '';
        if ($plural === '' || $plural === 'Points') {
            $core['name']   = ['singular' => ACORE_THEME_POINTS_SINGULAR, 'plural' => ACORE_THEME_POINTS_PLURAL];
            $core['before'] = '';
            $core['after']  = ACORE_THEME_POINTS_PLURAL;
            if (!isset($core['format']) || !is_array($core['format'])) {
                $core['format'] = ['type' => 'bigint', 'decimals' => 0, 'separators' => ['decimal' => '.', 'thousand' => ',']];
            }
            mycred_update_option('mycred_pref_core', $core);
            $log[] = 'myCred points named "' . ACORE_THEME_POINTS_PLURAL . '".';
        }
    }

    // myCred's WooCommerce gateway lives in its "gateway" add-on
    $addons = mycred_get_option('mycred_pref_addons', []);
    if (is_array($addons)) {
        $active = isset($addons['active']) && is_array($addons['active']) ? $addons['active'] : [];
        if (!in_array('gateway', $active, true)) {
            $active[]         = 'gateway';
            $addons['active'] = $active;
            mycred_update_option('mycred_pref_addons', $addons);
            $log[] = 'myCred gateway add-on activated.';
        }
    }

    // WooCommerce prices in points
    update_option('woocommerce_currency', 'MYC');
    update_option('woocommerce_currency_pos', 'right_space');
    update_option('woocommerce_price_num_decimals', 0);

    // and paid with points
    $gateway = get_option('woocommerce_mycred_settings', []);
    $gateway = is_array($gateway) ? $gateway : [];
    $gateway['enabled'] = 'yes';
    if (empty($gateway['title']) || $gateway['title'] === 'Pay with myCRED') {
        $gateway['title'] = 'Pay with ' . ACORE_THEME_POINTS_PLURAL;
    }
    update_option('woocommerce_mycred_settings', $gateway);

    $log[] = 'Store prices are in ' . ACORE_THEME_POINTS_PLURAL . ' and paid with them (myCred).';
    return true;
}

/** Switching to this theme installs what's missing right away (the admin is the one switching). */
add_action('after_switch_theme', function () {
    $log = [];
    acore_theme_ensure_plugins($log, (defined('WP_CLI') && WP_CLI) || current_user_can('install_plugins'));
    if (!empty($log)) {
        error_log('ACore Development plugins: ' . implode(' | ', $log));
    }
});
