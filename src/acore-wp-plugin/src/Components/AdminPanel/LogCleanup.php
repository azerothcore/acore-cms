<?php

namespace ACore\Components\AdminPanel;

use ACore\Utils\AcoreUtils;

const ACORE_LOG_CLEANUP_ACTION = 'acore_cleanup_logs';
const ACORE_LOG_CLEANUP_BATCH = 1000;

/**
 * Logs that can be cleaned from Tools, keyed by the `acore_log` form value.
 * Both tables live in the current site's prefix, like the code that writes them.
 */
function acore_log_cleanup_targets(): array
{
    global $wpdb;
    return [
        'soap' => [
            'table'  => $wpdb->prefix . ACORE_SOAP_LOGS_TABLENAME,
            'column' => 'executed_at',
            'label'  => __('SOAP logs', 'acore-wp-plugin'),
        ],
        'login_history' => [
            'table'  => $wpdb->prefix . 'acore_login_history',
            'column' => 'login_at',
            'label'  => __('login history (GeoIP) logs', 'acore-wp-plugin'),
        ],
    ];
}

/**
 * Parses a strict Y-m-d date that is not in the future (site timezone).
 *
 * @return string|null The normalized date, or null when invalid.
 */
function acore_log_cleanup_parse_date(string $raw): ?string
{
    $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw, wp_timezone());
    if (!$date || $date->format('Y-m-d') !== $raw) {
        return null;
    }
    // Compared as strings: both are zero-padded Y-m-d.
    if ($raw > current_time('Y-m-d')) {
        return null;
    }
    return $raw;
}

add_action('admin_post_' . ACORE_LOG_CLEANUP_ACTION, __NAMESPACE__ . '\acore_handle_log_cleanup');

function acore_handle_log_cleanup()
{
    if (!current_user_can('manage_options')) {
        wp_die(__('You do not have sufficient permissions to access this page.'), 403);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        wp_die(__('Invalid request.', 'acore-wp-plugin'), 405);
    }

    $targets = acore_log_cleanup_targets();
    $log = isset($_POST['acore_log']) ? sanitize_key(wp_unslash($_POST['acore_log'])) : '';
    if (!isset($targets[$log])) {
        wp_die(__('Unknown log type.', 'acore-wp-plugin'), 400);
    }
    check_admin_referer(ACORE_LOG_CLEANUP_ACTION . '_' . $log, 'acore_log_cleanup_nonce');

    $target = $targets[$log];
    $toolsUrl = admin_url('admin.php?page=' . ACORE_SLUG . '-tools');
    $finish = function (string $message, string $type) use ($toolsUrl) {
        AcoreUtils::set_flash_message($message, $type);
        wp_safe_redirect($toolsUrl);
        exit;
    };

    $raw = isset($_POST['acore_before']) ? trim((string) wp_unslash($_POST['acore_before'])) : '';
    $before = acore_log_cleanup_parse_date($raw);
    if ($before === null) {
        $finish(__('Enter a valid date (YYYY-MM-DD) that is not in the future. Nothing was deleted.', 'acore-wp-plugin'), 'error');
    }

    global $wpdb;
    $table = $target['table'];
    // Case-insensitive: with lower_case_table_names=1 MySQL lists a `WP_` prefix as `wp_`.
    $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
    if (!is_string($found) || strcasecmp($found, $table) !== 0) {
        $finish(sprintf(
            /* translators: 1: log name, 2: database table name */
            __('There are no %1$s to delete: the table %2$s does not exist on this site.', 'acore-wp-plugin'),
            $target['label'],
            $table
        ), 'warning');
    }

    // Batches keep each DELETE short so the table is not locked for long on large logs.
    $deleted = 0;
    do {
        $rows = $wpdb->query($wpdb->prepare(
            "DELETE FROM `{$table}` WHERE `{$target['column']}` < %s LIMIT %d",
            $before . ' 00:00:00',
            ACORE_LOG_CLEANUP_BATCH
        ));
        if ($rows === false) {
            $finish(sprintf(
                /* translators: 1: number of rows, 2: log name, 3: database error */
                __('Deleting stopped after %1$s rows of %2$s because of a database error: %3$s', 'acore-wp-plugin'),
                number_format_i18n($deleted),
                $target['label'],
                $wpdb->last_error
            ), 'error');
        }
        $deleted += $rows;
    } while ($rows === ACORE_LOG_CLEANUP_BATCH);

    $finish(sprintf(
        /* translators: 1: number of rows, 2: log name, 3: date as YYYY-MM-DD */
        _n('Deleted %1$s row of %2$s older than %3$s.', 'Deleted %1$s rows of %2$s older than %3$s.', $deleted, 'acore-wp-plugin'),
        number_format_i18n($deleted),
        $target['label'],
        $before
    ), 'success');
}
