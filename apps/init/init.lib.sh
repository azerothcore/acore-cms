#!/bin/bash

# Function to check if a plugin is installed
is_plugin_installed() {
    wp plugin is-installed "$1" --allow-root
    return $?
}

is_theme_installed() {
    wp theme is-installed "$1" --allow-root
    return $?
}

# Special handling for plugin activations that should only be done once
handle_plugin_activation_once() {
    local plugin_slug="$1"
    local activation_flag="/usr/src/wordpress/.${plugin_slug}.activated"

    if [ -f "$activation_flag" ]; then
        echo "Plugin $1 has already been activated; skipping."
        return
    fi

    if is_plugin_installed "$plugin_slug"; then
        if ! wp plugin is-active "$plugin_slug" --allow-root; then
            echo "Activating plugin: $1..."
            wp plugin activate "$plugin_slug" --allow-root
            # Mark as activated
            touch "$activation_flag"
        else
            echo "Plugin $1 is already active."
            # Mark as activated if not marked already
            touch "$activation_flag"
        fi
    else
        echo "Plugin $1 is not installed; skipping."
    fi
}

# Activates a theme on a fresh install only ($2 = 1), so an existing site is never switched away from its own theme.
# $3 = 1: this start installed WordPress; otherwise a fresh install is being retried (its first start didn't complete).
# Returns 1 when the activation fails: nothing is recorded, so the next start tries again.
# The flag is a WordPress option rather than a file: /usr/src/wordpress isn't a volume and is reset when the container
# is recreated, while the database keeps the option.
handle_theme_activation_once() {
    local theme_slug="$1"
    local is_first_install="${2:-0}"
    local installed_now="${3:-1}"
    local activation_option="acore_init_theme_${theme_slug//-/_}_handled"

    if wp option get "$activation_option" --allow-root >/dev/null 2>&1; then
        echo "Theme $1 has already been handled; skipping."
        return
    fi

    if [ "$is_first_install" != "1" ]; then
        echo "Existing site: theme $1 is not activated automatically (activate it in Appearance > Themes if you want it)."
        wp option add "$activation_option" "existing-site" --autoload=no --allow-root >/dev/null
        return
    fi

    # a retried fresh install whose admin has picked another theme meanwhile keeps it (a bundled twenty* theme is
    # WordPress's own default, not a choice)
    local active_theme=""
    if [ "$installed_now" != "1" ]; then
        active_theme="$(wp theme list --status=active --field=name --allow-root 2>/dev/null)"
    fi
    if [ -n "$active_theme" ] && [ "$active_theme" != "$theme_slug" ] && [[ "$active_theme" != twenty* ]]; then
        echo "Theme $active_theme is already active: theme $1 is not activated automatically."
        wp option add "$activation_option" "existing-site" --autoload=no --allow-root >/dev/null
        return
    fi

    if is_theme_installed "$theme_slug"; then
        # On multisite a theme must be enabled for the network before a site can use it
        if wp core is-installed --network --allow-root >/dev/null 2>&1; then
            wp theme enable "$theme_slug" --network --allow-root || echo "Could not network-enable theme $1."
        fi

        echo "Activating theme: $1..."
        if ! wp theme activate "$theme_slug" --allow-root; then
            echo "Could not activate theme $1; it is retried on the next start."
            return 1
        fi
        wp option add "$activation_option" "activated" --autoload=no --allow-root >/dev/null
    else
        echo "Theme $1 is not installed; skipping."
    fi
}

# Function to batch install and activate plugins
batch_install_and_activate_plugins() {
    local plugins_list=("${@}")
    local plugins_to_install=()
    local plugin_sources=()

    # Function for parallel check
    check_plugin_installed() {
        local plugin="$1"
        IFS='|' read -r plugin_name plugin_slug plugin_source <<< "$plugin"
        if [ -z "$plugin_source" ]; then
            plugin_source=$plugin_slug
        fi
        if ! is_plugin_installed "$plugin_slug"; then
            echo "$plugin"
        fi
    }

    if command -v xargs >/dev/null 2>&1; then
        export -f is_plugin_installed
        export -f check_plugin_installed
        mapfile -t not_installed < <(
            printf "%s\n" "${plugins_list[@]}" | xargs -P4 -I{} bash -c 'check_plugin_installed "$@"' _ {}
        )
    else
        echo "Warning: xargs not found, falling back to sequential check. Please install xargs for better performance."
        not_installed=()
        for plugin in "${plugins_list[@]}"; do
            IFS='|' read -r plugin_name plugin_slug plugin_source <<< "$plugin"
            if [ -z "$plugin_source" ]; then
                plugin_source=$plugin_slug
            fi
            if ! is_plugin_installed "$plugin_slug"; then
                not_installed+=("$plugin")
            fi
        done
    fi

    for plugin in "${not_installed[@]}"; do
        IFS='|' read -r plugin_name plugin_slug plugin_source <<< "$plugin"
        if [ -z "$plugin_source" ]; then
            plugin_source=$plugin_slug
        fi
        plugins_to_install+=("$plugin_slug")
        plugin_sources+=("$plugin_source")
        echo "Adding $plugin_name ($plugin_source) to batch installation..."
    done

    if [ ${#plugins_to_install[@]} -gt 0 ]; then
        echo "Installing plugins: ${plugin_sources[*]}..."
        for i in "${!plugins_to_install[@]}"; do
            wp plugin install "${plugin_sources[$i]}" --activate --allow-root || echo "Failed to install ${plugin_sources[$i]}"
        done
    else
        echo "All plugins are already installed."
    fi
}

# Function to batch install and activate themes
batch_install_and_activate_themes() {
    local themes_list=("${@}")
    local themes_to_install=()
    local theme_sources=()

    for theme in "${themes_list[@]}"; do
        IFS='|' read -r theme_name theme_slug theme_source <<< "$theme"
        if [ -z "$theme_source" ]; then
            theme_source=$theme_slug
        fi

        if ! is_theme_installed "$theme_slug"; then
            echo "Adding $theme_name ($theme_source) to batch installation..."
            themes_to_install+=("$theme_slug")
            theme_sources+=("$theme_source")
        else
            echo "Theme $theme_name is already installed. Skipping installation."
        fi
    done

    if [ ${#themes_to_install[@]} -gt 0 ]; then
        echo "Installing themes: ${theme_sources[*]}..."
        for i in "${!themes_to_install[@]}"; do
            wp theme install "${theme_sources[$i]}" --activate --allow-root || echo "Failed to install ${theme_sources[$i]}"
        done
    else
        echo "All themes are already installed."
    fi
}

