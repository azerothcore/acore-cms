<?php

namespace ACore\Hooks\User;

use ACore\Manager\ACoreServices;

// After the password check (priority 20), so a wrong password doesn't reveal that the account is banned.
add_filter('authenticate', __NAMESPACE__ . '\acore_block_banned_login', 100);

function acore_block_banned_login($user)
{
    // An administrator with a banned game account must still be able to manage the site.
    if (!($user instanceof \WP_User) || user_can($user, 'manage_options')) {
        return $user;
    }

    try {
        $services = ACoreServices::I();
        $account  = $services->getAccountRepo()->findOneByUsername($user->user_login);
        $banned   = $account && $services->getAccountBannedRepo()->isActiveById($account->getId());
    } catch (\Exception $e) {
        // The website stays usable while the game database is offline.
        error_log('[acore] ban check at login failed: ' . $e->getMessage());
        return $user;
    }

    if (!$banned) {
        return $user;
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
