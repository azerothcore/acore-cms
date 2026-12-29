<?php

namespace ACore\Hooks\User;

use ACore\Manager\ACoreServices;

/** Whether the game account of the user has an active ban. Throws when the auth DB can't be read. */
function acore_has_active_game_ban(\WP_User $user): bool
{
    // The authserver clears `active` only while it's running, so check the end date too.
    return (bool) ACoreServices::I()->getAccountEm()->getConnection()->executeQuery(
        "SELECT 1 FROM `account_banned` b INNER JOIN `account` a ON a.`id` = b.`id`
         WHERE a.`username` = ? AND b.`active` = 1
           AND (b.`unbandate` = 0 OR b.`unbandate` = b.`bandate` OR b.`unbandate` > UNIX_TIMESTAMP())
         LIMIT 1",
        [$user->user_login]
    )->fetchOne();
}

/** The error to show when the user can't log in because of an active ban on the game account, or null. */
function acore_banned_login_error(\WP_User $user): ?\WP_Error
{
    // An administrator with a banned game account must still be able to manage the site.
    // A scheduled account deletion can only be cancelled after logging in, until its date.
    if (user_can($user, 'manage_options') || acore_delete_account_due_at($user->ID) > time()) {
        return null;
    }

    try {
        $banned = acore_has_active_game_ban($user);
    } catch (\Throwable $e) {
        error_log('[acore] ban check at login failed, login allowed: ' . $e->getMessage());
        return null;
    }

    if (!$banned) {
        return null;
    }

    /**
     * Filters the error shown to a banned player at login, e.g. to add a link to the support.
     *
     * @param string   $message HTML.
     * @param \WP_User $user
     */
    $message = apply_filters(
        'acore_banned_login_message',
        esc_html__('Your account is banned. Please contact the support.', 'acore-wp-plugin'),
        $user
    );

    return new \WP_Error('acore_account_banned', $message);
}

// After the password check (priority 20), so a wrong password doesn't reveal that the account is banned.
add_filter('authenticate', __NAMESPACE__ . '\acore_block_banned_login', 100);

function acore_block_banned_login($user)
{
    return $user instanceof \WP_User ? (acore_banned_login_error($user) ?? $user) : $user;
}

// Application passwords (REST API) don't go through the "authenticate" filter.
add_action('wp_authenticate_application_password_errors', __NAMESPACE__ . '\acore_block_banned_application_password', 10, 2);

function acore_block_banned_application_password(\WP_Error $error, \WP_User $user)
{
    $banned = acore_banned_login_error($user);
    if ($banned) {
        $error->add($banned->get_error_code(), $banned->get_error_message());
    }
}
