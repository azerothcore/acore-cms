<?php

namespace ACore\Manager;

use ACore\Manager;

class UserValidator {

    const PASSWORD_MIN_LENGTH = 4;
    const PASSWORD_LENGTH = 16;
    const USERNAME_LENGTH = 16;
    const PASSWORD_VALID_CHARS = "/[a-zA-Z0-9\!\#\$%\&'\(\)\*\+,\-\.\/\:;\<\=\>\?@\[\]\^_`\{\}~]+/";
    const PASSWORD_CHARS_LIST = "abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789";

	/**
	 * Static-only class.
	 */
	private function __construct() {}

    public static function validatePassword($password)
    {
        if (strlen($password) < UserValidator::PASSWORD_MIN_LENGTH) {
            return sprintf(
                __("Password is too short (%s), please use at least %s characters", 'acore_wp_plugin'),
                strlen($password), UserValidator::PASSWORD_MIN_LENGTH
            );
        }

        $match = [];
        preg_match( UserValidator::PASSWORD_VALID_CHARS, $password, $match );
        if (!isset($match[0]) || empty($match[0]) || $match[0] !== $password) {
            // Split by character, not by byte: esc_html() returns an empty string for broken UTF-8.
            $invalidChars = preg_split('//u', preg_replace(UserValidator::PASSWORD_VALID_CHARS, '', $password), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $invalidChars = str_replace(' ', __('space', 'acore_wp_plugin'), array_unique($invalidChars));
            return sprintf(
                __("Password has the following invalid characters: <b>%s</b>", 'acore_wp_plugin'),
                implode(' ', $invalidChars)
            );
        }

        // Comes after the character check: strlen() counts bytes, so "ä" would count twice.
        if (strlen($password) > UserValidator::PASSWORD_LENGTH) {
            return sprintf(
                __("Password is too long (%s), please use %s characters or fewer", 'acore_wp_plugin'),
                strlen($password), UserValidator::PASSWORD_LENGTH
            );
        }

        // password looks good
        return true;
    }
}
