#!/bin/bash

# Function to handle errors
error_handler() {
    echo "An error occurred. Exiting..."
    exit 1
}

# Trap errors and call the error_handler function
trap 'error_handler' ERR

# List of plugins to install and activate
# Format: "Plugin Name|plugin-source"
# Source can be: slug (from WP repo), URL, or file path
plugins_install=(
    "WooCommerce|woocommerce"
    "WPGraphQL|wp-graphql"
    "WPGraphQL ACF|wpgraphql-acf"
    "myCred|mycred"
    "Advanced Custom Fields|advanced-custom-fields"
    "Wordpress Importer|wordpress-importer"
)

# List of themes to install
# Format: "Theme Name|theme-source"
# Source can be: slug (from WP repo), URL, or file path
themes_install=()

# List of plugins to activate only once (already present in container)
plugins_activate_only=(
    "ACore WP Plugins|acore-wp-plugins"
)

# List of themes to activate on a fresh install only (already present in container); existing sites keep their theme
themes_activate_only=(
    "ACore Development|acore-development"   # the default theme: info page and a ready-to-test shop
)

APPS_FOLDER="$( cd "$( dirname "${BASH_SOURCE[0]}" )/.." && pwd )"

source "$APPS_FOLDER/bash-lib/src/event/hooks.sh"

# Load external plugin configurations from mounted directory
EXTERNAL_CONFIG_DIR="/conf/init"
if [ -d "$EXTERNAL_CONFIG_DIR" ]; then
    echo "Loading external plugin configurations from $EXTERNAL_CONFIG_DIR..."
    
    # Load all .conf files
    for config_file in "$EXTERNAL_CONFIG_DIR"/*.conf; do
        if [ -f "$config_file" ]; then
            echo "Loading configuration from: $config_file"
            source "$config_file"
        fi
    done
else
    echo "No external plugin configurations found at $EXTERNAL_CONFIG_DIR. Using defaults only."
fi

CURPATH="$( cd "$( dirname "${BASH_SOURCE[0]}" )" && pwd )"

# Wait for the database to be available
echo "Waiting for database to be ready..."
until nc -z -v -w30 wp-db 3306; do
    echo "Waiting for database connection..."
    sleep 5
done
echo "Database is ready!"

# Execute the entrypoint script with the php-fpm command (use -v to only print the version and exit)
bash /usr/local/bin/docker-entrypoint.sh "php-fpm" "-v"

# Create the WordPress configuration file if it doesn't exist
if [ ! -f /var/www/html/wp-config.php ]; then
    echo "Creating wp-config.php..."
    wp config create --dbname=wordpress --dbuser=wordpress --dbpass=wordpress --dbhost=wp-db --allow-root
fi

IS_FIRST_INSTALL=0

# Perform the initial WordPress installation if it hasn't been installed yet
if ! wp core is-installed --allow-root; then
    IS_FIRST_INSTALL=1

    if [ $WORDPRESS_MULTISITE = "false" ]; then
        echo "Installing WordPress without multisite support..."
        wp core install --url="$WORDPRESS_URL" \
            --title="$WORDPRESS_TITLE" \
            --admin_user="$WORDPRESS_ADMIN_USER" \
            --admin_password="$WORDPRESS_ADMIN_PASSWORD" \
            --admin_email="$WORDPRESS_ADMIN_EMAIL" \
            --allow-root
    else
        echo "Installing WordPress with multisite support..."
        wp core multisite-install --url="$WORDPRESS_URL" ${WORDPRESS_MULTISITE_USE_SUBDOMAIN:+--subdomains} \
        --title="$WORDPRESS_TITLE" \
        --admin_user="$WORDPRESS_ADMIN_USER" \
        --admin_password="$WORDPRESS_ADMIN_PASSWORD" \
        --admin_email="$WORDPRESS_ADMIN_EMAIL" \
        --allow-root
    fi

    # Marks the install as fresh until its first start completes, so a start interrupted before then still counts as a
    # fresh install on the next one (wp core is-installed is already true by then)
    wp option add acore_init_fresh_install 1 --autoload=no --allow-root >/dev/null
fi

IS_FRESH_INSTALL=$IS_FIRST_INSTALL
if [ "$IS_FRESH_INSTALL" != "1" ] && wp option get acore_init_fresh_install --allow-root >/dev/null 2>&1; then
    echo "The first start of this install did not complete: setting it up as a fresh install."
    IS_FRESH_INSTALL=1
fi

# WordPress's environment type follows ENVIRONMENT (DOCKER_ENVIRONMENT in .env): development, staging, production or
# local. In development / local everyone can use the ACore Development theme's test payment, otherwise only admins.
case "${ENVIRONMENT:-production}" in
    development|staging|production|local) WP_ENV_TYPE="${ENVIRONMENT}" ;;
    *) WP_ENV_TYPE="production" ;;
esac
echo "Setting WP_ENVIRONMENT_TYPE to $WP_ENV_TYPE..."
wp config set WP_ENVIRONMENT_TYPE "$WP_ENV_TYPE" --type=constant --allow-root || echo "Could not set WP_ENVIRONMENT_TYPE."

wp maintenance-mode activate --allow-root || echo "Maintenance mode already activated or failed to activate."

# Install and activate plugins and themes
source "$CURPATH/init.lib.sh"

batch_install_and_activate_plugins "${plugins_install[@]}"
batch_install_and_activate_themes "${themes_install[@]}"

# Handle Acore WP Plugins activation
for plugin in "${plugins_activate_only[@]}"; do
    IFS='|' read -r plugin_name plugin_slug <<< "$plugin"

    echo "Activating $plugin_name ($plugin_slug) only once..."
    handle_plugin_activation_once "$plugin_slug"
done

# Handle themes activation only once
THEME_ACTIVATION_FAILED=0
for theme in "${themes_activate_only[@]}"; do
    IFS='|' read -r theme_name theme_slug <<< "$theme"

    echo "Activating theme $theme_name ($theme_slug) on a fresh install only..."
    handle_theme_activation_once "$theme_slug" "$IS_FRESH_INSTALL" "$IS_FIRST_INSTALL" || THEME_ACTIVATION_FAILED=1
done

# ACore Development theme: install the shop plugins and set up the test shop now (on page loads the theme only does
# it for administrators). Twice: plugins activated by the first run are only loaded by the second.
if [ "$(wp theme list --status=active --field=name --allow-root 2>/dev/null)" = "acore-development" ]; then
    echo "Setting up the ACore Development test shop..."
    # --if-needed: only until it has completed once per theme version, so later restarts keep your shop settings
    wp acore-dev setup --if-needed --allow-root || echo "ACore Development setup: first run incomplete."
    wp acore-dev setup --if-needed --allow-root || echo "ACore Development setup failed: an administrator's visit or wp acore-dev setup retries it."
fi

# Correct permissions for non-root operations
chown -R www-data:www-data /run /var/www/html/

# setfacl is not supported on Windows bind mounts (NTFS) - make it non-fatal
setfacl -R -m u:$DOCKER_USER_ID:rwx /var/www/html/ || echo "Warning: setfacl not supported on this filesystem (Windows bind mount?), skipping ACL setup."
setfacl -R -d -m u:$DOCKER_USER_ID:rwx /var/www/html/ || echo "Warning: setfacl default ACL not supported, skipping."

# Start a proxy from 127.0.0.1:6379 to the Redis container
socat TCP-LISTEN:6379,fork TCP:redis:6379 &

# kept while a fresh install's theme activation failed, so the next start still treats it as fresh and retries
if [ "$THEME_ACTIVATION_FAILED" = "0" ]; then
    wp option delete acore_init_fresh_install --allow-root >/dev/null 2>&1 || true
fi

echo "Starting on_init_complete hooks..."
acore_event_runHooks "on_init_complete" "$IS_FIRST_INSTALL"

wp maintenance-mode deactivate --allow-root

exec "php-fpm"
