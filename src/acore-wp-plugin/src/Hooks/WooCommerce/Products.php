<?php

/* 3D viewer custom section and fields */

// Section 3D viewer under product settings
add_filter('woocommerce_product_data_tabs', 'add_3d_viewer_tab');
function add_3d_viewer_tab($tabs) {
    $tabs['3d_viewer_tab'] = array(
        'label' => __('3D viewer', 'woocommerce'), // Etichetta della scheda
        'target' => '3d_viewer_product_data',
        'class' => array('show_if_simple', 'show_if_variable'), // Tipi di prodotto in cui mostrare la scheda
    );
    return $tabs;
}

// add 3D viewer options
add_action('woocommerce_product_data_panels', 'add_custom_3d_checkbox_fields');
function add_custom_3d_checkbox_fields() {
    echo '<div id="3d_viewer_product_data" class="panel woocommerce_options_panel hidden">';

    // enable/disable 3D
    woocommerce_wp_checkbox( array(
        'id' => '_custom_3d_checkbox',
        'label' => __('3D Viewer', 'woocommerce'),
        'description' => __('Check this box to enable the 3D viewer for this product.', 'woocommerce'),
    ));

    woocommerce_wp_text_input(array(
        'id'            => '_3d_npc_displayid',
        'label'         => __('Force NPC displayid', 'woocommerce'),
        'description'   => __('Enter a specific Creature displayid.', 'woocommerce'),
        'desc_tip'      => 'true',
    ));

    woocommerce_wp_text_input(array(
        'id'            => '_3d_item_displayid',
        'label'         => __('Force item displayid', 'woocommerce'),
        'description'   => __('Enter a specific Item displayid.', 'woocommerce'),
        'desc_tip'      => 'true',
    ));

    woocommerce_wp_select(array(
        'id'            => '_3d_race',
        'label'         => __('Race (optional)', 'woocommerce'),
        'description'   => __('Race shown when no character is selected.', 'woocommerce'),
        'desc_tip'      => 'true',
        'options'       => array(
            '1' => __('Human', 'woocommerce'),
            '2' => __('Orc', 'woocommerce'),
            '3' => __('Dwarf', 'woocommerce'),
            '4' => __('Nightelf', 'woocommerce'),
            '5' => __('Undead', 'woocommerce'),
            '6' => __('Tauren', 'woocommerce'),
            '7' => __('Gnome', 'woocommerce'),
            '8' => __('Troll', 'woocommerce'),
            // '9' => __('Goblin', 'woocommerce'),
            '10' => __('Bloodelf', 'woocommerce'),
            '11' => __('Draenei', 'woocommerce'),
            '0' => __('Random', 'woocommerce'),
        ),
    ));

    woocommerce_wp_select(array(
        'id'            => '_3d_gender',
        'label'         => __('Gender (optional)', 'woocommerce'),
        'options'       => array(
            '2' => __('Random', 'woocommerce'),
            '0' => __('Male', 'woocommerce'),
            '1' => __('Female', 'woocommerce'),
        ),
    ));

    echo '</div>';
}

add_action('woocommerce_process_product_meta', 'save_3d_checkbox_field');
function save_3d_checkbox_field($post_id) {
    $enable_3d = isset($_POST['_custom_3d_checkbox']) ? 'yes' : 'no';
    update_post_meta($post_id, '_custom_3d_checkbox', $enable_3d);

    update_post_meta($post_id, '_3d_npc_displayid', acore_3d_viewer_posted_number('_3d_npc_displayid'));
    update_post_meta($post_id, '_3d_item_displayid', acore_3d_viewer_posted_number('_3d_item_displayid'));
    update_post_meta($post_id, '_3d_race', acore_3d_viewer_posted_number('_3d_race'));
    update_post_meta($post_id, '_3d_gender', acore_3d_viewer_posted_number('_3d_gender'));
}

// Empty string when the field is missing or empty, otherwise a non-negative integer as string.
function acore_3d_viewer_posted_number($field) {
    $value = isset($_POST[$field]) ? trim(sanitize_text_field(wp_unslash($_POST[$field]))) : '';
    return $value === '' ? '' : (string) absint($value);
}
?>
